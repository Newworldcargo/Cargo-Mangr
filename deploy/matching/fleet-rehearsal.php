<?php

use Modules\Cargo\Services\Mobile\CollectionPlanner;

if (PHP_SAPI !== 'cli') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$key = fn () => bin2hex(random_bytes(16));
$utc = fn ($offset) => gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
$point = fn ($i) => ['lat'=>-15.40 + 0.001 * $i, 'lon'=>28.25];
$scope = 'truck_'.random_int(10000000, 99999999);
$shifts = [];
$failure = null;
try {
    $go = new CollectionPlanner(true);
    if ($go->ready()['tenant'] !== 'nwc_rehearsal') throw new RuntimeException('WRONG_TENANT');
    $batch = ['capability'=>$scope, 'depot'=>$point(0), 'radius_m'=>5000, 'speed_kph'=>24,
        'start_at'=>$utc(10), 'finish_by'=>$utc(3600)];
    foreach (['A','B','C'] as $i=>$id) {
        $batch['stops'][] = ['id'=>$id, 'party'=>'p'.$id, 'position'=>$point($i + 1),
            'ready_at'=>$batch['start_at'], 'finish_by'=>$batch['finish_by'],
            'service_s'=>60, 'authority_ref'=>$key()];
    }
    foreach (['A','B'] as $stop) {
        $id = $key();
        $go->observe([['id'=>$id, 'vehicle'=>'v'.$id, 'position'=>$point(0), 'capacity_g'=>500000,
            'verified'=>true, 'online'=>true, 'capability'=>$scope, 'observed_at'=>$utc(-1)]], $key());
        $go->shift(['rider'=>$id, 'vehicle'=>'v'.$id, 'version'=>0, 'until'=>$utc(7200),
            'evidence_ref'=>$key(), 'equipment'=>['volume_l'=>1000, 'aperture_mm'=>900, 'helpers'=>2]], $key());
        $shifts[] = $id;
        $batch['orders'][] = ['ref'=>$key(), 'pickup'=>$stop, 'delivery'=>'C',
            'mass_g'=>300000, 'volume_l'=>600, 'helpers'=>1, 'clearance_mm'=>400, 'priority'=>2];
    }
    foreach ([2,1,2] as $limit) {
        $result = $go->fleetPreview(['max_trucks'=>$limit] + $batch, $key());
        if ($result['planned'] !== $limit || count($result['routes']) !== $limit
            || $result['assigned'] !== 0 || count($result['unassigned']) !== 2 - $limit) {
            throw new RuntimeException('UNEXPECTED_FLEET_RESULT');
        }
        echo "PASS truck limit $limit, $limit planned, zero assigned\n";
    }
} catch (Throwable $e) {
    $failure = $e;
} finally {
    foreach ($shifts as $id) {
        try {
            $go->shift(['rider'=>$id, 'vehicle'=>'v'.$id, 'version'=>1,
                'until'=>null, 'evidence_ref'=>$key()], $key());
        } catch (Throwable $e) {
            $failure ??= $e;
        }
    }
}
if ($failure) {
    echo 'FAIL ', preg_match('/^[A-Z_]{2,60}$/D', $failure->getMessage()) ? $failure->getMessage() : 'FLEET_CHECK', PHP_EOL;
    exit(1);
}
echo "PASS fleet rehearsal shifts closed\n";
