<?php

use Modules\Cargo\Services\Mobile\CollectionPlanner;
use Modules\CustomerPortalApi\Services\Pricing\RoadRouting;

if (PHP_SAPI !== 'cli') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging')) exit(1);

// Public road midpoints in central Lusaka. No device fixes or account details.
$points = [
    ['lat'=>-15.41540295,'lon'=>28.28633970],
    ['lat'=>-15.40334585,'lon'=>28.29912245],
    ['lat'=>-15.41017670,'lon'=>28.31295265],
    ['lat'=>-15.42376810,'lon'=>28.30615300],
    ['lat'=>-15.39726500,'lon'=>28.32133120],
    ['lat'=>-15.42144625,'lon'=>28.27603315],
];
$key = fn () => bin2hex(random_bytes(16));
$utc = fn ($offset) => gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
$pin = fn ($p) => ['latitude'=>$p['lat'],'longitude'=>$p['lon']];
$branch = random_int(10000000, 99999999);
$shifts = [];
$error = null;
try {
    config(['nwc_matching.road_demand'=>true,'nwc_matching.road_fleet'=>true,
        'nwc_routes.provider'=>'go','nwc_routes.google_fallback'=>false]);
    $go = new CollectionPlanner(true);
    if ($go->ready()['tenant'] !== 'nwc_rehearsal') throw new RuntimeException('WRONG_TENANT');
    $router = app(RoadRouting::class);
    if (in_array('--coverage', $argv, true)) {
        $misses = 0;
        foreach ($points as $i=>$a) {
            foreach ($points as $j=>$b) {
                if ($i === $j) continue;
                try {
                    $route = $go->drivingRoute($a, $b, 'local_quote');
                    echo "PASS $i to $j ", $route['meters'], " m ", $route['seconds'], " s\n";
                } catch (RuntimeException $e) {
                    if ($e->getMessage() !== 'SEARCH_LIMIT_REACHED') throw $e;
                    $misses++;
                    echo "FAIL $i to $j SEARCH_LIMIT_REACHED\n";
                }
            }
        }
        try {
            $go->drivingRoute($points[0], ['lat'=>-16,'lon'=>26], 'local_quote');
            throw new RuntimeException('OFF_MAP_ACCEPTED');
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'OFF_MAP') throw $e;
            echo "PASS off-map rejected\n";
        }
        if ($misses) throw new RuntimeException('INCOMPLETE_ROAD_COVERAGE');
        exit(0);
    }
    foreach ([[0,1],[1,0],[1,2]] as [$i,$j]) {
        $route = $router->local($pin($points[$i]),$pin($points[$j]));
        if (($route['source'] ?? '') !== 'osm_road') throw new RuntimeException('PROVIDER_MISMATCH');
        echo "PASS OSM $i to $j ", $route['meters'], " m ", $route['seconds'], " s\n";
        // Optional billable comparison. Never switch the environment or save an invoice.
        if (in_array('--compare-google', $argv, true)) {
            config(['nwc_routes.provider'=>'google']);
            try {
                $reference = $router->local($pin($points[$i]),$pin($points[$j]));
                echo "PASS Google $i to $j ", $reference['meters'], " m ", $reference['seconds'], " s\n";
            } finally {
                config(['nwc_routes.provider'=>'go']);
            }
        }
    }
    foreach (['agent','driver'] as $role) {
        $id = $key();
        $cap = $role.'_'.$branch;
        $go->courier($id, 'v'.$id, $cap, 10000, $points[0], $utc(-1));
        if ($go->delivery($cap, $key(), $points[1], $points[2], 1000) !== [$id]) {
            throw new RuntimeException('ROAD_RANKING_FAILED');
        }
        echo "PASS $role road ranking\n";
    }

    $id = $key();
    $scope = 'truck_'.$branch;
    $go->observe([['id'=>$id, 'vehicle'=>'v'.$id, 'position'=>$points[0], 'capacity_g'=>500000,
        'verified'=>true, 'online'=>true, 'capability'=>$scope, 'observed_at'=>$utc(-1)]], $key());
    $go->shift(['rider'=>$id, 'vehicle'=>'v'.$id, 'version'=>0, 'until'=>$utc(7200),
        'evidence_ref'=>$key(), 'equipment'=>['volume_l'=>1000, 'aperture_mm'=>900, 'helpers'=>2]], $key());
    $shifts[] = $id;
    $batch = ['capability'=>$scope, 'depot'=>$points[0], 'radius_m'=>5000, 'speed_kph'=>30,
        'start_at'=>$utc(10), 'finish_by'=>$utc(7000)];
    foreach (['A','B'] as $i=>$name) {
        $batch['stops'][] = ['id'=>$name, 'party'=>'p'.$name, 'position'=>$points[$i+1],
            'ready_at'=>$batch['start_at'], 'finish_by'=>$batch['finish_by'],
            'service_s'=>60, 'authority_ref'=>$key()];
    }
    $batch['orders'][] = ['ref'=>$key(), 'pickup'=>'A', 'delivery'=>'B',
        'mass_g'=>300000, 'volume_l'=>600, 'helpers'=>1, 'clearance_mm'=>400, 'priority'=>2];
    $preview = $go->fleetPreview($batch,$key());
    if ($preview['planned'] !== 1 || $preview['assigned'] !== 0 || count($preview['unassigned'])) {
        throw new RuntimeException('ROAD_FLEET_FAILED');
    }
    echo "PASS road fleet preview, zero assignments\n";
    $batch['stops'][1]['position'] = ['lat'=>-16,'lon'=>26];
    $unreachable = $go->fleetPreview($batch,$key());
    if ($unreachable['assigned'] !== 0 || $unreachable['planned'] !== 0
        || ($unreachable['unassigned'][0]['reason'] ?? '') !== 'OFF_MAP') {
        throw new RuntimeException('FLEET_COVERAGE_REASON');
    }
    echo "PASS off-map fleet stop remains unassigned\n";
} catch (Throwable $e) {
    $error = $e;
} finally {
    foreach ($shifts as $id) {
        try {
            $go->shift(['rider'=>$id, 'vehicle'=>'v'.$id, 'version'=>1,
                'until'=>null, 'evidence_ref'=>$key()], $key());
        } catch (Throwable $e) {
            $error ??= $e;
        }
    }
}
if ($error) {
    echo 'FAIL ', preg_match('/^[A-Z_]{2,60}$/D', $error->getMessage()) ? $error->getMessage() : 'ROAD_CHECK', PHP_EOL;
    exit(1);
}
