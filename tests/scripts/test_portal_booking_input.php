<?php
// Standalone contract replay: php tests/scripts/test_portal_booking_input.php [mobile fixture JSON]
require __DIR__.'/../../Modules/CustomerPortalApi/Services/PortalBookingInput.php';
use Modules\CustomerPortalApi\Services\PortalBookingInput;

$fixtures = json_decode(file_get_contents($argv[1] ?? __DIR__.'/../fixtures/mobile-booking-v1.json'),true,512,JSON_THROW_ON_ERROR);
$count=0;
$expect = function (array $payload, bool $valid, string $name) use (&$count) {
    $result=PortalBookingInput::validate($payload,strtotime('2026-12-31T12:00:00Z'));
    if (($result['errors'] === []) !== $valid) throw new RuntimeException($name.': '.json_encode($result['errors']));
    $count++;
    return $result;
};
foreach ($fixtures as $service=>$payload) {
    $result=$expect($payload,true,$service.' exact mobile projection');
    if ($result['rows'] !== [['name'=>'Synthetic box','quantity'=>2,'weight'=>2.0,'amount'=>3.5]]) throw new RuntimeException('normalized cargo differs');
}
foreach (['import','intercity','custom'] as $service) {
    $p = $fixtures[$service];
    $p['form']['phone'] = '202 555 0123';
    $p['form']['senderPhone'] = '(212) 555-0199';
    $result = $expect($p, true, $service.' national contact numbers');
    if ($result['form']['phone'] !== '2025550123' || $result['form']['senderPhone'] !== '2125550199')
        throw new RuntimeException('Unexpected country code on national contact');
    foreach (['0000000000','123456789','12345678901','2025550123x'] as $invalid) {
        $p['form']['phone'] = $invalid;
        $expect($p, false, $service.' invalid national phone');
    }
}
$p = $fixtures['local'];
$p['form']['phone'] = '2025550123';
$expect($p, false, 'local recipient requires a Zambian mobile number');
foreach (['import','intercity'] as $service) {
    $p=$fixtures[$service];
    $p['form']['phone']='0044 7700 900000';
    $p['form']['senderPhone']='+86 138 0000 0000';
    $result=$expect($p,true,$service.' international contacts');
    if ($result['form']['phone'] !== '+447700900000' || $result['form']['senderPhone'] !== '+8613800000000')
        throw new RuntimeException('International phone codes changed');
    $p['form']['phone']='+123';
    $expect($p,false,$service.' invalid phone');
}
$p=$fixtures['local'];
$p['form']['senderPhone']='+8613800000000';
$expect($p,false,'local sender requires Zambia number');
foreach ([0,-1,1.5,100001,'2',null] as $invalid) {
    $p=$fixtures['local']; $p['cargoRows'][]=['name'=>'Another','quantity'=>$invalid];
    $expect($p,false,'invalid mixed row quantity');
}
foreach (['weight','amount'] as $field) {
    foreach ([-1,null,'2',1e17] as $invalid) {
        $p=$fixtures['local']; $p['cargoRows'][0][$field]=$invalid; $p['draft']['cargoItems'][0][$field]=$invalid;
        $expect($p,false,'invalid '.$field);
    }
}
foreach ([
    ['local',['form'=>['phone'=>'0000000000']]],
    ['local',['form'=>['phone'=>'+447700900000']]],
    ['local',['form'=>['vehicleType'=>'unapproved']]],
    ['local',['form'=>['destination'=>' ']]],
    ['local',['form'=>['destinationLatitude'=>-15.3665,'destinationLongitude'=>28.3206]]],
    ['local',['form'=>['pickupLatitude'=>91]]],
    ['local',['form'=>['schedule'=>'scheduled','scheduledAt'=>'2026-02-31T12:00:00Z'],'draft'=>['schedule'=>'scheduled']]],
    ['local',['form'=>['schedule'=>'scheduled','scheduledAt'=>'2026-12-31T11:59:59Z'],'draft'=>['schedule'=>'scheduled']]],
    ['local',['form'=>['schedule'=>'scheduled','scheduledAt'=>'2026-12-31T12:00:00+39:00'],'draft'=>['schedule'=>'scheduled']]],
    ['local',['version'=>2]],['local',['service'=>['local']]],
    ['local',['draft'=>['service'=>'custom']]],
    ['local',['cargoRows'=>[['quantity'=>3]]]],
    ['local',['draft'=>['cargoItems'=>[['id'=>'']]]]],
    ['intercity',['form'=>['fulfilment'=>'other'],'draft'=>['fulfilment'=>'other']]],
    ['import',['form'=>['supplierEmail'=>'invalid@']]],
    ['import',['form'=>['transportMode'=>'road'],'draft'=>['method'=>'road']]],
    ['import',['form'=>['pickupBranchId'=>'bad']]],
    ['custom',['form'=>['requestType'=>'unsupported'],'draft'=>['requestType'=>'unsupported']]],
    ['custom',['form'=>['sender'=>'']]],
] as [$svc,$patch]) $expect(array_replace_recursive($fixtures[$svc],$patch),false,$svc.' '.json_encode($patch));
$p=$fixtures['local']; $p['form']['schedule']='scheduled'; $p['draft']['schedule']='scheduled'; $p['form']['scheduledAt']='2026-12-31T12:00:00Z';
$expect($p,true,'current minute allowed');
$p=$fixtures['local']; unset($p['version'],$p['draft']);$p['cargoRows']=[['description'=>'Legacy box','qty'=>'2','amount'=>'$42.50']];
$expect($p,true,'unversioned legacy values');
$p['cargoRows'][0]['amount']='abc'; $expect($p,false,'garbage currency');
echo "PASS $count submission contract cases\n";
