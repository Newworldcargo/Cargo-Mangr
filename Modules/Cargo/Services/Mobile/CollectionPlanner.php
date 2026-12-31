<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/** Private staging matching client. The engine is the sole route optimizer. */
final class CollectionPlanner
{
    use TruckDispatch, FleetPreview;

    private const HOST = 'http://127.0.0.1:9087';
    private const ID = '/^[A-Za-z0-9_-]{1,96}$/D';
    private array $credentials;

    public function __construct(bool $rehearsal = false)
    {
        if (!app()->environment('staging') || !config('nwc_matching.enabled')) {
            throw new RuntimeException('MATCHING_DISABLED');
        }
        $tenant = $rehearsal ? 'nwc_rehearsal' : 'nwc_stage';
        $path = config('nwc_matching.credentials').'/'.$tenant.'.json';
        $keys = is_readable($path) ? json_decode(file_get_contents($path), true) : null;
        if (($keys['tenant'] ?? null) !== $tenant) throw new RuntimeException('MATCHING_NOT_CONFIGURED');
        foreach (['planner', 'fleet', 'roster'] as $name) {
            if (!is_string($keys[$name] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $keys[$name])) {
                throw new RuntimeException('MATCHING_NOT_CONFIGURED');
            }
        }
        $this->credentials = $keys;
    }

    private function request(string $principal, string $path, ?array $payload = null, ?string $key = null): array
    {
        $client = Http::acceptJson()->withOptions([
            'allow_redirects'=>false, 'connect_timeout'=>0.35, 'timeout'=>3, 'proxy'=>'',
        ]);
        if ($path !== '/readyz') {
            $client->withToken($this->credentials[$principal])
                ->withHeaders(['X-Tenant'=>$this->credentials['tenant']]);
        }
        if ($payload !== null) {
            $read = $principal === 'travel' && $path === '/v1/travel/route';
            if (!$read && !preg_match(self::ID, $key ?? '')) throw new InvalidArgumentException('INVALID_COMMAND_ID');
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > ($path === self::FLEET_PLAN ? self::FLEET_LIMIT : 16384)) throw new InvalidArgumentException('BODY_LIMIT');
            if (!$read) $client->withHeaders(['Idempotency-Key'=>$key]);
            $client->withBody($json, 'application/json');
        }
        try {
            $response = $payload === null ? $client->get(self::HOST.$path) : $client->post(self::HOST.$path);
        } catch (\Throwable $e) {
            throw new RuntimeException('MATCHING_UNAVAILABLE');
        }
        $data = $response->json();
        if (!$response->successful()) {
            $code = $data['code'] ?? null;
            throw new RuntimeException(is_string($code) && preg_match('/^[A-Z_]{2,64}$/D', $code)
                ? $code : 'MATCHING_HTTP_ERROR', $response->status());
        }
        if (!is_array($data)) throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        return $data;
    }

    private static function roadSpeed(): int
    {
        $speed = filter_var(config('nwc_matching.road_speed_kph'), FILTER_VALIDATE_INT);
        if ($speed < 1 || $speed > 150) throw new RuntimeException('INVALID_ROAD_SPEED');
        return $speed;
    }

    private static function demandOptions(): array
    {
        return config('nwc_matching.road_demand') === true ? ['road_speed_kph'=>self::roadSpeed()] : [];
    }

    /** Internal route preview. Keep GPS geometry and provider credentials off the mobile response. */
    public function drivingRoute(array $from, array $to, string $capability): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $this->credentials['travel'] ?? '')
            || !preg_match(self::ID, $capability)) throw new RuntimeException('TRAVEL_NOT_CONFIGURED');
        $route = $this->request('travel', '/v1/travel/route', [
            'from'=>self::pin($from), 'to'=>self::pin($to), 'capability'=>$capability,
            'depart_at'=>now()->toRfc3339String(), 'speed_kph'=>self::roadSpeed(),
        ]);
        foreach (['distance_m'=>2000000, 'seconds'=>86400] as $field=>$limit) {
            $value = $route[$field] ?? null;
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value <= 0 || $value > $limit) {
                throw new RuntimeException('INVALID_ROAD_ROUTE');
            }
        }
        return ['meters'=>max(1, (int) round($route['distance_m'])), 'seconds'=>(int) ceil($route['seconds']),
            'source'=>'osm_road'];
    }

    public function ready(): array
    {
        if (($this->request('planner', '/readyz')['ready'] ?? false) !== true) {
            throw new RuntimeException('MATCHING_NOT_READY');
        }
        // A healthy process can still have stale tenant credentials after rotation.
        try {
            $this->route(str_repeat('0', 32));
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 404 || $error->getMessage() !== 'NOT_FOUND') {
                throw $error;
            }
        }
        return ['ready'=>true, 'tenant'=>$this->credentials['tenant']];
    }

    private static function fields(array $row, array $allowed): void
    {
        if (array_diff(array_keys($row), $allowed)) throw new InvalidArgumentException('UNEXPECTED_FIELD');
    }

    public function observe(array $trucks, string $key): array
    {
        if (!array_is_list($trucks) || !$trucks || count($trucks) > 32) throw new InvalidArgumentException('INVALID_FRAME');
        foreach ($trucks as $truck) {
            self::fields($truck, ['id','vehicle','position','observed_at','online','verified','capability','capacity_g','completed','jobs']);
            self::fields($truck['position'] ?? [], ['lat','lon']);
            if (!preg_match('/^(nwc_truck|truck_[1-9][0-9]*)$/D', $truck['capability'] ?? '') || !is_bool($truck['verified'] ?? null)
                || !is_bool($truck['online'] ?? null)) throw new InvalidArgumentException('INVALID_TRUCK');
        }
        return $this->frame($trucks, $key);
    }

    private function frame(array $trucks, string $key): array
    {
        $result = $this->request('fleet', '/v1/resources/bulk', $trucks, $key);
        if (($result['accepted'] ?? null) !== count($trucks)) throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        return ['accepted'=>count($trucks)];
    }

    public function courier(string $id, string $vehicle, string $capability, int $grams, array $point, string $observed): array
    {
        self::fields($point, ['lat','lon']);
        if (!preg_match('/^(agent|driver)_[1-9][0-9]*$/D', $capability) || $grams < 1) {
            throw new InvalidArgumentException('INVALID_COURIER');
        }
        $row = ['id'=>$id, 'vehicle'=>$vehicle, 'capability'=>$capability, 'position'=>$point,
            'capacity_g'=>$grams, 'observed_at'=>$observed, 'online'=>true, 'verified'=>true];
        return $this->frame([$row], hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)));
    }

    /** Preview only. Laravel owns the offer, acceptance and custody transaction. */
    public function delivery(string $capability, string $ref, array $from, array $to, int $grams): array
    {
        self::fields($from, ['lat','lon']);
        self::fields($to, ['lat','lon']);
        $reply = $this->request('planner', '/v1/plans', [
            'profile'=>'dispatch.delivery', 'assignment_mode'=>'offer', 'external_ref'=>$ref,
            'capability'=>$capability, 'pickup'=>$from, 'destination'=>$to,
            'mass_g'=>$grams, 'radius_m'=>config('nwc_matching.radius_m'),
        ] + self::demandOptions(), $ref);
        return self::ranking($reply);
    }

    private static function ranking(array $reply): array
    {
        if (($reply['search_complete'] ?? null) !== true) throw new RuntimeException('INCOMPLETE_SEARCH');
        if (config('nwc_matching.road_demand') === true && ($reply['mode'] ?? '') !== 'ROAD_ETA') {
            throw new RuntimeException('ROAD_RANKING_REQUIRED');
        }
        if (($reply['state'] ?? '') === 'NO_FEASIBLE_MATCH') return [];
        $rows = $reply['candidates'] ?? null;
        if (($reply['state'] ?? '') !== 'ranked' || !is_array($rows) || !array_is_list($rows) || !$rows) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        return array_map(static function ($row) {
            if (!is_string($row['id'] ?? null) || !preg_match(self::ID, $row['id'])) {
                throw new RuntimeException('INVALID_ENGINE_RESPONSE');
            }
            return $row['id'];
        }, $rows);
    }

    public function shift(array $shift, string $key): array
    {
        self::fields($shift, ['rider','vehicle','version','until','equipment','evidence_ref']);
        self::fields($shift['equipment'] ?? [], ['volume_l','aperture_mm','helpers']);
        if (!is_int($shift['version'] ?? null) || !array_key_exists('until', $shift)
            || ($shift['until'] !== null && !is_array($shift['equipment'] ?? null))) {
            throw new InvalidArgumentException('INVALID_SHIFT');
        }
        $result = $this->request('roster', '/v1/dispatch/shifts', $shift, $key);
        if (($result['rider'] ?? null) !== ($shift['rider'] ?? '') || ($result['version'] ?? null) !== $shift['version'] + 1) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        return ['version'=>$result['version'], 'until'=>$result['until']];
    }

    public function roster(string $driver): array
    {
        if (!preg_match(self::ID, $driver)) throw new InvalidArgumentException('INVALID_DRIVER');
        $shift = $this->request('roster', '/v1/dispatch/shifts/'.$driver);
        if (($shift['rider'] ?? null) !== $driver || !is_int($shift['version'] ?? null)) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        return ['version'=>$shift['version'], 'until'=>$shift['until']];
    }

    /** Prepare once per approved plan. The caller retains the exact matrix for retries. */
    public function travelTimes(array $manifest): array
    {
        if (isset($manifest['stops']) === isset($manifest['visits']) || isset($manifest['travel_s'])) {
            throw new InvalidArgumentException('INVALID_MATRIX_REQUEST');
        }
        $stops = $manifest['stops'] ?? $manifest['visits'];
        if (!is_array($stops) || !array_is_list($stops) || !$stops || count($stops) > 12) {
            throw new InvalidArgumentException('INVALID_MATRIX_REQUEST');
        }
        $points = [self::pin($manifest['depot'] ?? [])];
        foreach ($stops as $stop) $points[] = self::pin($stop['position'] ?? []);
        $pins = array_map(fn ($p) => ['latitude'=>$p['lat'],'longitude'=>$p['lon']],$points);
        return ['travel_s'=>app(\Modules\CustomerPortalApi\Services\Pricing\RoadRouting::class)->matrix($pins)];
    }

    public function plan(array $round, string $key): array
    {
        // Never translate a customer address into a collection or use the Ntumai profile.
        if (array_diff(array_keys($round), ['office','depot','radius_m','start_at','return_by','travel_s','visits'])
            || empty($round['visits']) || empty($round['travel_s'])) throw new InvalidArgumentException('INVALID_ROUND');
        self::fields($round['depot'] ?? [], ['lat','lon']);
        foreach ($round['visits'] as $visit) {
            self::fields($visit, ['agent','position','ready_at','finish_by','service_s','release_ref','parcels']);
            self::fields($visit['position'] ?? [], ['lat','lon']);
            foreach ($visit['parcels'] ?? [] as $parcel) {
                self::fields($parcel, ['ref','mass_g','volume_l','clearance_mm','helpers']);
            }
        }
        $result = $this->request('planner', '/v1/routes', $round, $key);
        if (($result['office'] ?? null) !== ($round['office'] ?? '') || ($result['state'] ?? '') !== 'draft') {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        if (empty($result['reason'])) {
            $expected = array_column($round['visits'], 'agent');
            $received = array_column($result['sequence'] ?? [], 'agent');
            sort($expected);
            sort($received);
            if ($received !== $expected) throw new RuntimeException('INCOMPLETE_SEQUENCE');
        }
        return $this->summary($result);
    }

    public function route(string $id): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) throw new InvalidArgumentException('INVALID_ROUTE_ID');
        $result = $this->request('planner', '/v1/routes/'.$id);
        if (($result['id'] ?? null) !== $id) throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        return $this->summary($result);
    }

    private function summary(array $route): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $route['id'] ?? '') || !is_int($route['version'] ?? null)
            || !is_string($route['state'] ?? null) || $route['version'] < 1
            || (empty($route['reason']) && (empty($route['driver']) || empty($route['vehicle'])
                || empty($route['sequence']) || empty($route['return_at'])))) {
            throw new RuntimeException('INVALID_ENGINE_RESPONSE');
        }
        // Never forward GPS, release authorities or raw parcel manifests to the console.
        if (isset($route['sequence'])) {
            $route['sequence'] = array_map(static fn (array $stop) =>
                array_intersect_key($stop, ['agent'=>true, 'finish_at'=>true]), $route['sequence']);
        }
        if (isset($route['itinerary'])) {
            $route['itinerary'] = array_map(static fn (array $step) => array_intersect_key($step,
                array_flip(['stop_id','finish_at','after_g','after_l'])), $route['itinerary']);
        }
        if (isset($route['pending'])) {
            $gps = $route['pending']['gps_delay'] ?? null;
            $route['pending'] = ['return_at'=>$route['pending']['return_at'],
                'sequence'=>array_map(static fn (array $stop) => array_intersect_key($stop,['agent'=>true,'finish_at'=>true]),
                    $route['pending']['sequence'])];
            // Only a proposal. Acknowledgement and custody must remain separate.
            if ($gps !== null) {
                if (!is_string($gps['stop_id'] ?? null) || !preg_match(self::ID, $gps['stop_id'])
                    || !is_int($gps['delay_s'] ?? null) || $gps['delay_s'] < 1
                    || !is_int($gps['next_leg_s'] ?? null) || $gps['next_leg_s'] < 1) {
                    throw new RuntimeException('INVALID_ENGINE_RESPONSE');
                }
                $route['pending']['gps_delay'] = array_intersect_key($gps,
                    array_flip(['stop_id','delay_s','next_leg_s']));
            }
        }
        return array_intersect_key($route, array_flip(['id','version','office','state','reason','driver','vehicle',
            'sequence','itinerary','return_at','pending','next_stop','load_g','load_l']));
    }
}
