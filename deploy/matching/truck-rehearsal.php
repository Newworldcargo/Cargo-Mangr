<?php
// Run from the Laravel root. Never accept real shipment data or tenant overrides here.
use Modules\Cargo\Services\Mobile\CollectionPlanner;

if (PHP_SAPI !== 'cli') exit(1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

function verifyTruck(bool $condition, string $step): void
{
    if (!$condition) throw new RuntimeException("FAIL $step");
    echo "PASS $step\n";
}

$run = bin2hex(random_bytes(8));
$key = fn () => bin2hex(random_bytes(16));
$utc = fn ($offset) => gmdate('Y-m-d\TH:i:s\Z',time()+$offset);
$point = fn ($i) => ['lat'=>-15.40+0.001*$i,'lon'=>28.25];
$truck = 't'.$run;
$replacement = 'r'.$run;
$agent = 'a'.$run;
$branch = random_int(10000000,99999999);
$shifts = [];
$failure = null;
try {
    $go = new CollectionPlanner(true);
    verifyTruck($go->ready()['tenant'] === 'nwc_rehearsal','isolated Go tenant');
    $seed = function ($id, $pos) use ($go,$utc,$key,&$shifts) {
        $go->observe([['id'=>$id,'vehicle'=>'v'.$id,'position'=>$pos,'capacity_g'=>500000,'verified'=>true,
            'online'=>true,'capability'=>'nwc_truck','observed_at'=>$utc(-1)]],$key());
        if (!isset($shifts[$id])) {
            $go->shift(['rider'=>$id,'vehicle'=>'v'.$id,'version'=>0,'until'=>$utc(7200),
                'evidence_ref'=>$key(),'equipment'=>['volume_l'=>1000,'aperture_mm'=>900,'helpers'=>2]],$key());
            $shifts[$id] = true;
        }
    };
    $seed($truck,$point(0));
    $go->courier($agent,'v'.$agent,'agent_'.$branch,5000,$point(0),$utc(-1));
    $finish = function ($job) use ($go,$key) {
        foreach (['pickup'=>'in_transit','deliver'=>'completed'] as $action=>$expected) {
            $job = $go->legAction($job['id'],$action,['version'=>$job['version'],'rider'=>$job['rider'],
                'evidence_ref'=>$key()],$key());
            if ($job['state'] !== $expected) throw new RuntimeException('CUSTODY_FAILED');
        }
        return $job;
    };
    foreach ([
        'customer_customer'=>['pickup'=>$point(0),'destination'=>$point(2)],
        'customer_warehouse'=>['pickup'=>$point(0),'warehouse'=>$point(1)],
        'warehouse_customer'=>['warehouse'=>$point(1),'destination'=>$point(2)],
        'agent_customer'=>['agent'=>$point(1),'destination'=>$point(2)],
        'customer_agent_warehouse'=>['pickup'=>$point(0),'agent'=>$point(1),'warehouse'=>$point(2)],
    ] as $scenario=>$pins) {
        $manifest = $pins + ['reference'=>$key(),'mass_g'=>3000,'scenario'=>$scenario,'branch'=>$branch];
        $plan = $go->truckPreview($manifest);
        $command = $key();
        $job = $go->beginLeg($manifest,$command);
        if ($job !== $go->beginLeg($manifest,$command)) throw new RuntimeException('REPLAY_FAILED');
        if ($scenario === 'customer_agent_warehouse') {
            verifyTruck($job['state']==='offered' && $job['rider']===$agent,'agent acceptance required');
            try {
                $go->beginLeg($manifest,$key(),$job['id']);
                throw new RuntimeException('EARLY_HANDOFF');
            } catch (RuntimeException $e) {
                verifyTruck($e->getMessage()==='HANDOFF_REQUIRED','truck blocked before agent handoff');
            }
            $job = $go->legAction($job['id'],'accept',['rider'=>$agent,'version'=>$job['version'],
                'offer_id'=>$job['offer_id'],'evidence_ref'=>$key()],$key());
            $done = $finish($job);
            try {
                $go->beginLeg(['warehouse'=>$point(5)]+$manifest,$key(),$done['id']);
                throw new RuntimeException('REDIRECTED_HANDOFF');
            } catch (RuntimeException $e) {
                verifyTruck($e->getMessage()==='LEG_MISMATCH','changed warehouse blocked');
            }
            $job = $go->beginLeg($manifest,$key(),$done['id']);
        }
        verifyTruck(end($plan)['recommended']===$truck && $job['state']==='assigned' && $job['rider']===$truck
            && $finish($job)['custody']==='recipient' && $go->leg($job['id'])['state']==='completed',$scenario);
    }

    $round = ['office'=>'hub','depot'=>$point(0),'radius_m'=>500,'start_at'=>$utc(-2),'return_by'=>$utc(2400)];
    foreach (range(0,6) as $i) {
        foreach (range(0,6) as $j) $round['travel_s'][$i][$j] = abs($i-$j)*120;
        if (!$i) continue;
        $visit = ['agent'=>'stop'.$i,'position'=>$point($i),'ready_at'=>$utc(-60),'finish_by'=>$utc($i===2?420:3600),
            'service_s'=>120,'release_ref'=>$key()];
        foreach ([1,2] as $box) $visit['parcels'][] = ['ref'=>$key(),'mass_g'=>40000,'volume_l'=>20,'clearance_mm'=>500,'helpers'=>1];
        $visits[$visit['agent']] = $visit;
        $round['visits'][] = $visit;
    }
    $r = $go->plan($round,$key());
    $act = function ($action,$fields=[]) use ($go,$key,&$r) {
        return $go->roundAction($r['id'],$action,['driver'=>$r['driver'],'version'=>$r['version'],'evidence_ref'=>$key()]+$fields,$key());
    };
    $r = $act('publish');
    $r = $act('ack');
    verifyTruck($r['state']==='active','published and acknowledged collection');
    $all = [];
    for ($i=0;$i<6;$i++) {
        $v = $visits[$r['sequence'][$i]['agent']];
        $refs = array_column($v['parcels'],'ref');
        array_push($all,...$refs);
        $pos = $v['position'];
        $r = $act('handover',['from'=>$v['agent'],'to'=>$r['driver'],'received'=>$refs,'condition'=>'good','position'=>$pos]);
        if ($i) continue;
        usleep(1100000);
        $seed($truck,$pos);
        $seed($replacement,$pos);
        $indices = array_flip(array_merge(['hub'],array_keys($visits)));
        $matrix = $round['travel_s'];
        $matrix[0] = $matrix[$indices[$v['agent']]];
        $matrix[0][0] = 0;
        $matrix[0][$indices[$v['agent']]] = 1;
        $old = array_column($r['sequence'],'agent');
        $matrix[$indices[$old[1]]][$indices[$old[2]]] = 7200;
        $r = $act('reroute',['position'=>$pos,'travel_s'=>$matrix]);
        $new = array_column($r['pending']['sequence'],'agent');
        verifyTruck(array_column($r['sequence'],'agent')===$old && $new[1]===$old[1] && $new[2]!==$old[2],'reroute pending with next stop locked');
        $r = $act('ack');
        verifyTruck(array_column($r['sequence'],'agent')===$new && !isset($r['pending']),'driver acknowledged reroute');
        $r = $act('breakdown');
        $handoff = ['to'=>$replacement,'vehicle'=>'v'.$replacement,'position'=>$pos,'condition'=>'good',
            'next_leg_s'=>120,'release_ref'=>$key(),'acceptance_ref'=>$key(),'received'=>$refs];
        try {
            $act('transfer',['received'=>[$refs[0]]]+$handoff);
            throw new RuntimeException('PARTIAL_TRANSFER');
        } catch (RuntimeException $e) {
            verifyTruck($e->getMessage()==='INCOMPLETE_MANIFEST' && $go->route($r['id'])===$r
                && $r['state']==='recovery','partial transfer rejected and custody frozen');
        }
        $r = $act('transfer',$handoff);
        verifyTruck($r['driver']===$replacement && $r['state']==='active' && $r['load_g']===80000,'full truck replacement');
    }
    $r = $act('handover',['from'=>$replacement,'to'=>'hub','received'=>$all,'condition'=>'good','position'=>$point(0)]);
    verifyTruck($r['state']==='completed' && $r['load_g']===0 && count($all)===12,'six agents and all twelve warehouse receipts');

    // Six pickups and six recipients. No two 300 kg parcels fit the same 500 kg truck.
    $multi = ['capability'=>'nwc_truck','depot'=>$point(0),'radius_m'=>500,'start_at'=>$utc(-5),
        'finish_by'=>$utc(3600),'evidence_ref'=>$key()];
    $scans = [];
    foreach (range(0,12) as $i) {
        foreach (range(0,12) as $j) $multi['travel_s'][$i][$j] = abs($i-$j)*15;
        if (!$i) continue;
        $stop = 's'.$i;
        $multi['stops'][] = ['id'=>$stop,'party'=>'party'.$i,'position'=>$point($i),
            'ready_at'=>$utc(-10),'finish_by'=>$utc(3600),'service_s'=>30,'authority_ref'=>$key()];
        if ($i<=6) {
            $to = 's'.($i+6);
            $ref = $key();
            $multi['parcels'][] = ['ref'=>$ref,'pickup'=>$stop,'delivery'=>$to,'mass_g'=>300000,
                'volume_l'=>600,'helpers'=>1,'clearance_mm'=>600];
            $scans[$stop] = ['picked_up'=>[$ref],'delivered'=>[]];
            $scans[$to] = ['picked_up'=>[],'delivered'=>[$ref]];
        }
    }
    $draft = $go->multiStop($multi,$key());
    verifyTruck($draft['state']==='draft' && count($draft['itinerary'])===12,'twelve-stop draft');
    $publish = $key();
    $r = $go->multiStop($multi,$publish,true);
    verifyTruck($r['state']==='published' && $r===$go->multiStop($multi,$publish,true),'atomic multi-stop publication replay');
    $r = $act('ack');
    foreach ($r['itinerary'] as $index=>$step) {
        $stop = $step['stop_id'];
        $i = (int)substr($stop,1);
        $receipt = ['position'=>$point($i),'party'=>'party'.$i,'stop_id'=>$stop,'condition'=>'good']+$scans[$stop];
        if ($index===0) {
            try {
                $act('stop',['picked_up'=>[]]+$receipt);
                throw new RuntimeException('EMPTY_SCAN_ACCEPTED');
            } catch (RuntimeException $e) {
                verifyTruck($e->getMessage()==='INCOMPLETE_MANIFEST' && $go->route($r['id'])===$r,'missing scan keeps custody unchanged');
            }
        }
        $r = $act('stop',$receipt);
        if ($r['load_g']!==($index%2===0 ? 300000 : 0) || $r['load_g']!==$step['after_g']
            || $r['load_l']!==$step['after_l'] || ($index<11 && $r['state']!=='active')) {
            throw new RuntimeException('LOAD_OR_RESERVATION_FAILED');
        }
    }
    verifyTruck($r['state']==='completed' && $r['load_g']===0,'six customers to six recipients with capacity enforced at every stop');
} catch (Throwable $e) {
    $failure = $e;
} finally {
    foreach ($shifts as $id=>$_) {
        try {
            $go->shift(['rider'=>$id,'vehicle'=>'v'.$id,'version'=>1,'until'=>null,'evidence_ref'=>$key()],$key());
        } catch (Throwable $e) { $failure ??= $e; }
    }
}
if ($failure) {
    echo 'FAIL ',preg_match('/^[A-Z_]{2,60}$/D',$failure->getMessage()) ? $failure->getMessage() : 'SCENARIO_CHECK',
        ' line ',$failure->getLine(),PHP_EOL;
    exit(1);
}
echo "PASS rehearsal shifts closed\n";
