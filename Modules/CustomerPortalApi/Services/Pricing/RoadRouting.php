<?php

namespace Modules\CustomerPortalApi\Services\Pricing;

use Illuminate\Support\Facades\Http;
use Modules\Cargo\Services\Mobile\CollectionPlanner;

final class RoadRouting
{
    public function enabled(): bool
    {
        return match (config('nwc_routes.provider')) {
            'straight_line' => false,
            'google' => true,
            'go' => app()->environment('staging') ? true : throw new RoadRoutingUnavailable,
            default => throw new RoadRoutingUnavailable,
        };
    }

    private function waypoint(array $pin): array
    {
        $coordinates = [];
        foreach (['latitude'=>90,'longitude'=>180] as $axis=>$limit) {
            $value = $pin[$axis] ?? null;
            if (!is_numeric($value) || !is_finite((float)$value) || abs($value)>$limit) throw new RoadRoutingUnavailable;
            $coordinates[$axis] = (float)$value;
        }
        return ['location'=>['latLng'=>$coordinates]];
    }

    private function request(string $path, string $mask, array $body): array
    {
        if (!$this->enabled() || (config('nwc_routes.provider') === 'go'
            && config('nwc_routes.google_fallback') !== true)) throw new RoadRoutingUnavailable;
        $file = config('nwc_routes.key_file');
        $socket = config('nwc_routes.socket');
        $host = 'https://routes.googleapis.com';
        $options = ['allow_redirects'=>false, 'connect_timeout'=>2, 'timeout'=>6, 'proxy'=>''];
        if ($socket !== '') {
            if (!defined('CURLOPT_UNIX_SOCKET_PATH') || !is_string($socket) || !str_starts_with($socket,'/')) {
                throw new RoadRoutingUnavailable;
            }
            $host = 'http://localhost';
            $options['curl'] = [CURLOPT_UNIX_SOCKET_PATH=>$socket];
        }
        try {
            $key = is_file($file) && is_readable($file) ? trim(file_get_contents($file)) : '';
            if (!preg_match('/^[A-Za-z0-9_-]{20,200}$/D',$key)) throw new RoadRoutingUnavailable;
            $response = Http::acceptJson()->withOptions($options)
                ->withHeaders(['X-Goog-Api-Key'=>$key,'X-Goog-FieldMask'=>$mask])
                ->post($host.$path,$body+['travelMode'=>'DRIVE','routingPreference'=>'TRAFFIC_UNAWARE']);
            $data = $response->json();
            if ($response->ok() && is_array($data)) return $data;
        } catch (\Throwable $error) {
            // Never disclose credentials, request coordinates or upstream diagnostics.
        }
        throw new RoadRoutingUnavailable;
    }

    private function seconds($duration): int
    {
        if (!is_string($duration) || !preg_match('/^[0-9]{1,6}(?:\.[0-9]{1,9})?s$/D',$duration)) {
            throw new RoadRoutingUnavailable;
        }
        $seconds = (int)ceil((float)substr($duration,0,-1));
        if ($seconds < 1 || $seconds > 86400) throw new RoadRoutingUnavailable;
        return $seconds;
    }

    public function local(array $from, array $to): array
    {
        if (config('nwc_routes.provider') === 'go') {
            $this->enabled();
            $point = function (array $pin): array {
                $coords = $this->waypoint($pin)['location']['latLng'];
                return ['lat'=>$coords['latitude'], 'lon'=>$coords['longitude']];
            };
            $start = $point($from);
            $end = $point($to);
            try {
                return app(CollectionPlanner::class)->drivingRoute($start, $end, 'local_quote');
            } catch (\RuntimeException $error) {
                // A disconnected road, invalid result or permission failure needs review.
                if (config('nwc_routes.google_fallback') !== true
                    || !in_array($error->getMessage(), ['OFF_MAP','AMBIGUOUS_ROAD','MATCHING_UNAVAILABLE','SEARCH_LIMIT_REACHED'], true)) {
                    throw new RoadRoutingUnavailable;
                }
            }
        }
        $data = $this->request('/directions/v2:computeRoutes','routes.distanceMeters,routes.duration',[
            'origin'=>$this->waypoint($from),'destination'=>$this->waypoint($to),
        ]);
        $route = $data['routes'][0] ?? [];
        $meters = $route['distanceMeters'] ?? null;
        if (!is_int($meters) || $meters <= 0) throw new RoadRoutingUnavailable;
        return ['meters'=>$meters,'seconds'=>$this->seconds($route['duration'] ?? null)];
    }

    /** The engine numbers the departure point zero, followed by stops in original input order. */
    public function matrix(array $pins): array
    {
        $n = count($pins);
        if (!array_is_list($pins) || $n < 2 || $n > 13) throw new RoadRoutingUnavailable;
        $points = array_map(fn ($pin) => ['waypoint'=>$this->waypoint($pin)],$pins);
        $rows = $this->request('/distanceMatrix/v2:computeRouteMatrix',
            'originIndex,destinationIndex,status,condition,duration',['origins'=>$points,'destinations'=>$points]);
        if (!array_is_list($rows) || count($rows) !== $n*$n) throw new RoadRoutingUnavailable;
        $matrix = array_fill(0,$n,array_fill(0,$n,null));
        foreach ($rows as $row) {
            $i = $row['originIndex'] ?? null;
            $j = $row['destinationIndex'] ?? null;
            if (!is_int($i) || !is_int($j) || min($i,$j)<0 || max($i,$j)>=$n || $matrix[$i][$j] !== null
                || ($row['status']['code'] ?? 0) !== 0 || ($row['condition'] ?? null) !== 'ROUTE_EXISTS') {
                throw new RoadRoutingUnavailable;
            }
            $matrix[$i][$j] = $i === $j ? 0 : $this->seconds($row['duration'] ?? null);
        }
        return $matrix;
    }
}
