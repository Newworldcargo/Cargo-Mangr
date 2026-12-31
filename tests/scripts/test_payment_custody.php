<?php
// Standalone source-contract check. In-memory queries exercise the real clearance
// and refund policies; they are NOT a Laravel/MariaDB locking or provider test.
namespace Fixture {
    final class Rows {
        public function __construct(private array $rows) {}
        public function count(): int { return count($this->rows); }
        public function first(): ?object { return $this->rows[0] ?? null; }
    }
    class Query {
        private array $predicates = [];
        private ?int $limit = null;
        private ?string $selected = null;
        private bool $descending = false;
        public function __construct(private array $rows = []) {}
        private function add(callable $p, bool $or = false): self { $this->predicates[] = [$p,$or]; return $this; }
        private function field(object $row, string $key) { return $row->{$key} ?? null; }
        private function compare($a,$b,string $op): bool {
            return match($op) { '=' => $a == $b, '!=' => $a != $b, default => throw new \LogicException($op) };
        }
        private function predicate(array $args): callable {
            if (is_callable($args[0])) {
                $nested = new self(); $args[0]($nested);
                return fn ($row) => $nested->matches($row);
            }
            [$key,$op,$value] = count($args) === 2 ? [$args[0],'=',$args[1]] : $args;
            return fn ($row) => $this->compare($this->field($row,$key),$value,$op);
        }
        private function matches(object $row): bool {
            $result = null;
            foreach ($this->predicates as [$p,$or]) $result = $result === null ? $p($row) : ($or ? ($result || $p($row)) : ($result && $p($row)));
            return $result ?? true;
        }
        public function where(...$args): self { return $this->add($this->predicate($args)); }
        public function orWhere(...$args): self { return $this->add($this->predicate($args),true); }
        public function whereNull($key): self { return $this->add(fn ($r) => $this->field($r,$key) === null); }
        private function values($values): array {
            if ($values instanceof self) return array_map(fn($r) => $r->{$values->selected},$values->all());
            if (is_callable($values)) { $query = new self(); $values($query); return $this->values($query); }
            return $values;
        }
        public function whereIn($key,$values): self { $v=$this->values($values); return $this->add(fn($r)=>in_array($this->field($r,$key),$v)); }
        public function orWhereIn($key,$values): self { $v=$this->values($values); return $this->add(fn($r)=>in_array($this->field($r,$key),$v),true); }
        public function whereNotIn($key,$values): self { return $this->add(fn($r)=>!in_array($this->field($r,$key),$values)); }
        public function orWhereNotIn($key,$values): self { return $this->add(fn($r)=>!in_array($this->field($r,$key),$values),true); }
        public function when($value,$callback): self { if($value) $callback($this); return $this; }
        public function select($field): self { $this->selected=$field; return $this; }
        public function from($name): self { $this->rows=DB::rows($name); return $this; }
        public function join($name,$a,$operator,$b): self {
            $rows=[];
            foreach($this->rows as $left) foreach(DB::rows($name) as $right) {
                $row=(object)array_merge((array)$left,(array)$right);
                if($this->compare($this->field($row,$a),$this->field($row,$b),$operator)) $rows[]=$row;
            }
            $this->rows=$rows; return $this;
        }
        public function latest($key): self { $this->descending=true; return $this; }
        public function orderByRaw($ignored): self { return $this; }
        public function lockForUpdate(): self { DB::$locks++; return $this; }
        public function limit($n): self { $this->limit=$n; return $this; }
        private function all(): array {
            $rows=array_values(array_filter($this->rows,fn($r)=>$this->matches($r)));
            if($this->descending) usort($rows,fn($a,$b)=>($b->id??0)<=>($a->id??0));
            return array_slice($rows,0,$this->limit);
        }
        public function get($columns=null): Rows { return new Rows($this->all()); }
        public function first(): ?object { return $this->get()->first(); }
        public function findOrFail($id): object { return $this->where('id',$id)->first() ?? throw new \RuntimeException('not found'); }
    }
    class DB {
        public static array $tables=[];
        public static int $locks=0;
        public static function rows($name): array {
            $parts=explode(' as ',$name); $rows=self::$tables[$parts[0]]??[];
            if(count($parts)===1) return $rows;
            return array_map(function($row) use ($parts) {
                $result=[];foreach((array)$row as $k=>$v) $result[$parts[1].'.'.$k]=$v; return (object)$result;
            },$rows);
        }
        public static function table($name): Query { return new Query(self::rows($name)); }
        public static function transactionLevel(): int { return 1; }
        public static function transaction($fn,$attempts=1) { return $fn(); }
    }
    class Model {
        public static string $table;
        public function __construct(array $fields) { foreach($fields as $k=>$v) $this->$k=$v; }
        public static function where(...$args): Query { return DB::table(static::$table)->where(...$args); }
        public static function from($name): Query { return DB::table($name); }
        public static function lockForUpdate(): Query { return DB::table(static::$table)->lockForUpdate(); }
    }
}
namespace Illuminate\Support\Facades {
    class DB extends \Fixture\DB {}
    class Schema { public static function hasTable($name): bool { return true; } }
}
namespace Modules\Cargo\Entities {
    #[\AllowDynamicProperties] class Shipment extends \Fixture\Model { public static string $table='shipments'; }
    #[\AllowDynamicProperties] class OnlineBookingRequest extends \Fixture\Model { public static string $table='online_booking_requests'; }
}
namespace App\Models {
    #[\AllowDynamicProperties] class Transxn extends \Fixture\Model { public static string $table='transxns'; const STATUS_VOIDED_DUPLICATE='voided_duplicate'; }
    #[\AllowDynamicProperties] class ShipmentPaymentReceipt extends \Fixture\Model { public static string $table='shipment_payment_receipts'; }
    #[\AllowDynamicProperties] class RefundRequest extends \Fixture\Model { public static string $table='refund_requests'; const STATUS_PENDING='pending'; }
}
namespace Modules\CustomerPortalApi\Models {
    #[\AllowDynamicProperties] class PortalPaymentIntent extends \Fixture\Model { public static string $table='customer_portal_payment_intents'; }
    #[\AllowDynamicProperties] class PortalShipmentDraft extends \Fixture\Model { public static string $table='customer_portal_shipment_drafts'; }
}
namespace Modules\CustomerPortalApi\Services {
    class StagingCollection { public const LIVE='https://blz.lipila.io'; public static bool $enabled=false; public static function active(): bool {return self::$enabled;} }
}
namespace {
    use Fixture\DB;
    use Modules\Cargo\Entities\{Shipment,OnlineBookingRequest};
    use Modules\Cargo\Services\Mobile\LocalDeliveryBill;
    use Modules\CustomerPortalApi\Models\{PortalPaymentIntent,PortalShipmentDraft};
    use Modules\CustomerPortalApi\Services\StagingCollection;
    use App\Models\{Transxn,ShipmentPaymentReceipt,RefundRequest};
    function app($class) { return new $class(); }
    require __DIR__.'/../../Modules/CustomerPortalApi/Services/PaymentAttemptGuard.php';
    require __DIR__.'/../../Modules/Cargo/Services/Mobile/LocalDeliveryBill.php';
    require __DIR__.'/../../app/Services/RefundService.php';
    $tests=0;
    function check($expected,$actual,$label) {
        global $tests; $tests++;
        if($expected!==$actual) throw new \RuntimeException($label.': expected '.var_export($expected,true).' got '.var_export($actual,true));
    }
    function fixture() {
        StagingCollection::$enabled=false;
        $s=new Shipment(['id'=>1,'booking_source'=>'online_booking','order_id'=>'B1','amount_to_be_collected'=>'20.00','client_id'=>3,'branch_id'=>4,'paid'=>1]);
        DB::$tables=[
            'shipments'=>[$s],
            'online_booking_requests'=>[new OnlineBookingRequest(['id'=>11,'shipment_id'=>1,'client_id'=>3,'branch_id'=>4,'reference'=>'B1','service'=>'local','status'=>'accepted','currency'=>'ZMW','quoted_amount'=>'20.00'])],
            'customer_portal_shipment_drafts'=>[new PortalShipmentDraft(['id'=>12,'shipment_id'=>1,'online_booking_id'=>11,'client_id'=>3,'status'=>'submitted'])],
            'transxns'=>[new Transxn(['id'=>13,'shipment_id'=>1,'status'=>'completed','currency'=>'ZMW','total'=>'20.00','collection_branch_id'=>4,'refunded_amount'=>'0.00','online_payment_details'=>['source'=>'local-delivery','booking_id'=>11,'base_minor'=>2000,'charges'=>[]]])],
            'shipment_payment_receipts'=>[new ShipmentPaymentReceipt(['id'=>14,'shipment_id'=>1,'currency'=>'ZMW','amount'=>'20.00','status'=>'active','refunded'=>false,'collection_branch_id'=>4,'method_of_payment'=>'Lipila mobile money','user_id'=>null])],
            'customer_portal_payment_intents'=>[new PortalPaymentIntent(['id'=>15,'intent_id'=>'I1','invoice_id'=>13,'shipment_id'=>1,'client_id'=>3,'receipt_id'=>14,'status'=>'succeeded','provider'=>'lipila','method'=>'mobile-money','currency'=>'ZMW','amount_minor'=>2000,'initiated_by'=>null,'provider_environment'=>'https://api.lipila.dev'])],
            'staging_live_collections'=>[],
            'mobile_assignments'=>[],
            'refund_requests'=>[],
        ];
        return $s;
    }
    $s=fixture();check(true,LocalDeliveryBill::cleared($s),'exact paid collection');
    check(true,DB::$locks>0,'current reads under transaction');
    $s->amount_to_be_collected='0.00'; check(true,LocalDeliveryBill::cleared($s),'manual price keeps zero collection');
    $cases=[
        ['shipments','paid',0],['shipments','booking_source','manual'],['shipments','order_id','OTHER'],['shipments','amount_to_be_collected','19.99'],
        ['online_booking_requests','status','pending'],['online_booking_requests','service','intercity'],['online_booking_requests','client_id',99],
        ['customer_portal_shipment_drafts','status','draft'],['customer_portal_shipment_drafts','shipment_id',2],
        ['transxns','status','refund_requested'],['transxns','status','partially_refunded'],['transxns','refunded_amount','0.01'],
        ['transxns','currency','USD'],['transxns','total','19.99'],['transxns','collection_branch_id',99],
        ['transxns','online_payment_details',['source'=>'other','booking_id'=>11,'base_minor'=>2000,'charges'=>[]]],
        ['transxns','online_payment_details',['source'=>'local-delivery','booking_id'=>99,'base_minor'=>2000,'charges'=>[]]],
        ['shipment_payment_receipts','refunded',true],['shipment_payment_receipts','status','pending'],
        ['shipment_payment_receipts','amount','19.99'],['shipment_payment_receipts','collection_branch_id',99],
        ['shipment_payment_receipts','user_id',7],['shipment_payment_receipts','method_of_payment','Cash'],
        ['customer_portal_payment_intents','status','review'],['customer_portal_payment_intents','status','processing'],
        ['customer_portal_payment_intents','status','failed'],['customer_portal_payment_intents','initiated_by',10],
        ['customer_portal_payment_intents','invoice_id',99],['customer_portal_payment_intents','receipt_id',99],
        ['customer_portal_payment_intents','amount_minor',1999],['customer_portal_payment_intents','currency','USD'],
        ['customer_portal_payment_intents','client_id',99],['customer_portal_payment_intents','provider_environment','https://unknown.test'],
    ];
    foreach($cases as [$table,$field,$value]) { $s=fixture(); DB::$tables[$table][0]->$field=$value;check(false,LocalDeliveryBill::cleared($s),"$table.$field"); }
    foreach(['transxns','shipment_payment_receipts','customer_portal_payment_intents'] as $table) {
        $s=fixture();$copy=clone DB::$tables[$table][0];$copy->id+=100;DB::$tables[$table][]=$copy;
        check(false,LocalDeliveryBill::cleared($s),"duplicate $table");
    }
    $s=fixture();DB::$tables['online_booking_requests']=[];$s->amount_to_be_collected='0.00';
    check(false,LocalDeliveryBill::cleared($s),'orphan cannot use legacy path');
    $s->booking_source=null;check(true,LocalDeliveryBill::cleared($s),'non-online legacy no collection');
    $s->amount_to_be_collected='oops';check(false,LocalDeliveryBill::cleared($s),'invalid legacy collection');
    $s=fixture();DB::$tables['customer_portal_payment_intents'][0]->provider_environment=StagingCollection::LIVE;
    check(false,LocalDeliveryBill::cleared($s),'disabled live environment');
    StagingCollection::$enabled=true;check(false,LocalDeliveryBill::cleared($s),'live unregistered reference');
    DB::$tables['staging_live_collections']=[(object)['reference'=>'I1','role'=>'customer']];
    check(true,LocalDeliveryBill::cleared($s),'registered customer live reference');
    DB::$tables['staging_live_collections'][0]->role='agent';check(false,LocalDeliveryBill::cleared($s),'wrong live reference role');
    $s=fixture();
    foreach(['agent_offer','assigned','collected','handover','in_transit','awaiting_customer'] as $state) {
        DB::$tables['mobile_assignments']=[(object)['id'=>34,'active_shipment'=>1,'state'=>$state]];
        foreach(['full','partial'] as $type) {
            try { (new \App\Services\RefundService())->applyRefund($s,1,$type,'test'); throw new \LogicException('refund succeeded'); }
            catch(\RuntimeException $e) {check(true,str_contains($e->getMessage(),'active mobile delivery'),"blocked $state/$type");}
        }
    }
    DB::$tables['mobile_assignments']=[]; DB::$tables['refund_requests']=[new RefundRequest(['id'=>21,'shipment_id'=>1,'status'=>'pending','transxn_id'=>13])];
    foreach([null,22] as $wrong) {
        try { (new \App\Services\RefundService())->applyRefund($s,1,'partial','test',$wrong);throw new \LogicException('refund succeeded'); }
        catch(\RuntimeException $e) {check(true,str_contains($e->getMessage(),'pending refund request'),'pending request not bypassed');}
    }
    echo "$tests payment/custody policy assertions passed\n";
}
