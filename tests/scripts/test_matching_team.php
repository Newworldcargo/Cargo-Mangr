<?php

// Standalone source-level regression: no framework, network or customer data.
require __DIR__.'/../../Modules/Cargo/Services/Mobile/MatchingTeam.php';

use Modules\Cargo\Services\Mobile\MatchingTeam;

$checks = 0;
function check($actual, $expected): void {
    global $checks;
    ++$checks;
    if ($actual !== $expected) throw new RuntimeException("Matching assertion $checks failed");
}
function row(int $user, int $grant, string $vehicle): array {
    return compact('user','grant','vehicle');
}

$a = row(1,11,'v1');
$b = row(2,12,'v2');
$d = row(1,21,'v3');
$e = row(3,22,'v1');
$f = row(4,23,'v4');
check(MatchingTeam::firstCompatible([$a,$b],[$d]),[$b,$d]);
check(MatchingTeam::firstCompatible([$a,$b],[$e]),[$b,$e]);
check(MatchingTeam::firstCompatible([$a,$b],[$d,$f]),[$a,$f]);
check(MatchingTeam::firstCompatible([$a,$b],[$f,$e]),[$a,$f]);
check(MatchingTeam::firstCompatible([$a],[row(2,11,'v4')]),null);
check(MatchingTeam::firstCompatible([$a],[$d,$e]),null);
check(MatchingTeam::firstCompatible([],[$d]),null);
check(MatchingTeam::firstCompatible([$a],[]),null);

// Deterministic exhaustive reference for randomized ranked lists, including
// repeated identities, grant aliases, shared equipment and empty shortlists.
mt_srand(31207);
for ($i=0; $i<20000; $i++) {
    $agents = $drivers = [];
    foreach (['agents','drivers'] as $role) {
        $n = mt_rand(0,12);
        for ($j=0; $j<$n; $j++) {
            ${$role}[] = row(mt_rand(1,8),mt_rand(1,10),'v'.mt_rand(1,6));
        }
    }
    $all = [];
    foreach ($agents as $ai=>$agent) foreach ($drivers as $di=>$driver) {
        if ($agent['user'] !== $driver['user'] && $agent['grant'] !== $driver['grant']
            && $agent['vehicle'] !== $driver['vehicle']) $all[] = [$ai,$di];
    }
    sort($all);
    $expected = $all ? [$agents[$all[0][0]],$drivers[$all[0][1]]] : null;
    check(MatchingTeam::firstCompatible($agents,$drivers),$expected);
}
$agents = $drivers = [];
for ($i=0; $i<MatchingTeam::MAX_PER_ROLE; $i++) {
    $agents[] = row(1,100+$i,'shared');
    $drivers[] = row(2,200+$i,'shared');
}
check(MatchingTeam::firstCompatible($agents,$drivers),null);
$agents[count($agents)-1] = $b;
$drivers[count($drivers)-1] = row(2,200,'v2'); // still incompatible with B
check(MatchingTeam::firstCompatible($agents,$drivers),[$agents[0],$drivers[count($drivers)-1]]);
echo "$checks matching team assertions passed.\n";
