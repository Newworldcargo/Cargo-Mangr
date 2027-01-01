<?php
require_once __DIR__.'/../../Modules/Cargo/Services/Mobile/BranchCount.php';
require_once __DIR__.'/../../Modules/Cargo/Services/Mobile/OperatorSettlement.php';
use Modules\Cargo\Services\Mobile\{BranchCount,OperatorSettlement};
$count=0;
$check=function($actual,$expected) use (&$count) {
    if ($actual !== $expected) throw new RuntimeException('Custody/settlement policy mismatch');
    $count++;
};
foreach ([[[],null],[[1],1],[[1,2],3],[['2','3.00'],5],[[0],null],[[-1],null],[[1.5],null],[[null],null],[['bad'],null],[[2147483647],2147483647],[[2147483647,1],null]] as [$rows,$expected]) {
    $check(BranchCount::sumPieces($rows),$expected);
}
foreach (['purchase','commission_pending','delivery','daily','fee_reversal','unknown'] as $kind) {
    foreach (['refund','payout','reversal','unknown'] as $case) {
        foreach ([-5,0,5] as $amount) {
            $expected = match($kind) {
                'purchase'=>$amount>0 && $case==='refund',
                'commission_pending'=>$amount>0 && in_array($case,['payout','reversal'],true),
                'daily','delivery'=>$amount<0 && $case==='reversal',
                default=>false,
            };
            $check(OperatorSettlement::validSource((object)['kind'=>$kind,'amount_minor'=>$amount],$case),$expected);
        }
    }
}
echo "Custody count and settlement source policy: $count assertions passed\n";
