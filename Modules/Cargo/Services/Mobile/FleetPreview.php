<?php

namespace Modules\Cargo\Services\Mobile;

use InvalidArgumentException;
use RuntimeException;

/** Trusted dispatch batches only. Go owns feasibility and sequencing. */
trait FleetPreview
{
    private const FLEET_PLAN = '/v1/routes/fleet/plan';
    public const FLEET_LIMIT = 524288;

    public function fleetPreview(array $batch, string $key): array
    {
        self::fields($batch, ['capability','depot','radius_m','start_at','finish_by','speed_kph',
            'max_trucks','stops','orders','legs','evidence_ref']);
        $max = $batch['max_trucks'] ?? 128;
        if ($max === 0) $max = 128;
        if (!is_int($batch['radius_m'] ?? null) || $batch['radius_m'] < 1 || $batch['radius_m'] > 10000
            || !is_int($batch['speed_kph'] ?? null) || $batch['speed_kph'] < 1 || $batch['speed_kph'] > 150
            || (isset($batch['evidence_ref']) && !preg_match(self::ID, $batch['evidence_ref']))
            || !preg_match('/^(nwc_truck|truck_[1-9][0-9]*)$/D', $batch['capability'] ?? '')
            || !is_int($max) || $max < 1 || $max > 128) {
            throw new InvalidArgumentException('INVALID_FLEET');
        }
        $batch['depot'] = self::pin($batch['depot'] ?? []);
        foreach (['orders'=>512, 'stops'=>1024, 'legs'=>4096] as $field=>$limit) {
            $rows = $batch[$field] ?? [];
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > $limit
                || count($rows) < ['orders'=>1, 'stops'=>2, 'legs'=>0][$field]) {
                throw new InvalidArgumentException('INVALID_BATCH');
            }
        }
        $sites = $orders = $used = $edges = [];
        foreach ($batch['stops'] as $i=>$stop) {
            self::fields($stop, ['id','party','position','ready_at','finish_by','service_s','authority_ref']);
            foreach (['id','party','authority_ref'] as $field) {
                if (!preg_match(self::ID, $stop[$field] ?? '')) throw new InvalidArgumentException('INVALID_STOP');
            }
            if (isset($sites[$stop['id']])) throw new InvalidArgumentException('DUPLICATE_STOP');
            $sites[$stop['id']] = true;
            $batch['stops'][$i]['position'] = self::pin($stop['position'] ?? []);
        }
        foreach ($batch['orders'] as $order) {
            self::fields($order, ['ref','pickup','delivery','mass_g','volume_l','clearance_mm','helpers','priority']);
            if (!preg_match(self::ID, $order['ref'] ?? '') || isset($orders[$order['ref']])
                || !isset($sites[$order['pickup'] ?? ''], $sites[$order['delivery'] ?? ''])
                || $order['pickup'] === $order['delivery']) throw new InvalidArgumentException('INVALID_ORDER');
            $used[$order['pickup']] = $used[$order['delivery']] = true;
            $orders[$order['ref']] = $order;
        }
        if (count($used) !== count($sites)) throw new InvalidArgumentException('UNUSED_STOP');
        foreach ($batch['legs'] ?? [] as $leg) {
            self::fields($leg, ['from','to','seconds']);
            if (!is_int($leg['seconds'] ?? null) || $leg['seconds'] < 1 || $leg['seconds'] > 86400
                || !is_string($leg['from'] ?? null) || !is_string($leg['to'] ?? null)
                || $leg['from'] === $leg['to'] || isset($edges[$leg['from']][$leg['to']])) {
                throw new InvalidArgumentException('INVALID_LEG');
            }
            $edges[$leg['from']][$leg['to']] = true;
            foreach (['from','to'] as $field) {
                if (($leg[$field] ?? null) !== '' && !isset($sites[$leg[$field] ?? ''])) {
                    throw new InvalidArgumentException('INVALID_LEG');
                }
            }
        }
        if (config('nwc_matching.road_fleet') === true) $batch['road_routing'] = true;
        $reply = $this->request('planner', self::FLEET_PLAN, $batch, $key);
        return self::checkedFleet($reply, $orders, $max, $batch['road_routing'] ?? false);
    }

    private static function checkedFleet(array $reply, array $orders, int $max, bool $road): array
    {
        $invalid = new RuntimeException('INVALID_FLEET_PREVIEW');
        if (($reply['state'] ?? '') !== 'preview' || ($reply['assigned'] ?? null) !== 0
            || !is_array($reply['routes'] ?? null) || !array_is_list($reply['routes'])
            || !is_array($reply['unassigned'] ?? null) || !array_is_list($reply['unassigned'])
            || count($reply['routes']) > $max) throw $invalid;

        $drivers = $vehicles = $routes = $left = [];
        $count = count($orders);
        foreach ($reply['routes'] as $route) {
            if (isset($route['route_id']) || isset($route['version'])
                || !preg_match(self::ID, $route['driver'] ?? '') || !preg_match(self::ID, $route['vehicle'] ?? '')
                || isset($drivers[$route['driver']]) || isset($vehicles[$route['vehicle']])
                || !is_array($route['orders'] ?? null) || !array_is_list($route['orders'])
                || !$route['orders'] || count($route['orders']) > 100
                || !is_array($route['stop_ids'] ?? null) || !array_is_list($route['stop_ids'])
                || count($route['stop_ids']) > 12 || !is_string($route['finish_at'] ?? null)
                || strtotime($route['finish_at']) === false) throw $invalid;
            $drivers[$route['driver']] = $vehicles[$route['vehicle']] = true;
            foreach (array_merge($route['orders'], $route['stop_ids']) as $id) {
                if (!is_string($id) || !preg_match(self::ID, $id)) throw $invalid;
            }
            $positions = array_flip($route['stop_ids']);
            $used = [];
            foreach ($route['orders'] as $ref) {
                $order = $orders[$ref] ?? null;
                if (!$order || ($positions[$order['pickup']] ?? 100) >= ($positions[$order['delivery']] ?? -1)) throw $invalid;
                $used[$order['pickup']] = $used[$order['delivery']] = true;
                unset($orders[$ref]);
            }
            if (count($used) !== count($route['stop_ids'])) throw $invalid;
            $routes[] = array_intersect_key($route, array_flip(['driver','vehicle','orders','stop_ids','finish_at']));
        }
        $planned = $count - count($orders);
        if (($reply['planned'] ?? null) !== $planned) throw $invalid;
        $reasons = ['NO_FEASIBLE_TRUCK','WINDOW_MISSED','TRUCK_LIMIT'];
        if ($road) $reasons = array_merge($reasons, ['OFF_MAP','AMBIGUOUS_ROAD','NO_ROAD_PATH']);
        foreach ($reply['unassigned'] as $row) {
            if (!isset($orders[$row['ref'] ?? '']) || !in_array($row['reason'] ?? '', $reasons, true)) throw $invalid;
            unset($orders[$row['ref']]);
            $left[] = ['ref'=>$row['ref'], 'reason'=>$row['reason']];
        }
        if ($orders) throw $invalid;
        return ['state'=>'preview','assigned'=>0,'planned'=>$planned,'routes'=>$routes,'unassigned'=>$left];
    }
}
