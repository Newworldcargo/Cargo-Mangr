<?php

// Exercise actual DeliveryMatching selection methods without Laravel. The
// fake query builder implements just these predicates; this is not SQL/lock proof.
namespace Symfony\Component\HttpKernel\Exception {
    interface HttpExceptionInterface { public function getStatusCode(); }
    class ConflictHttpException extends \RuntimeException implements HttpExceptionInterface {
        public function getStatusCode() { return 409; }
    }
    class Status extends \RuntimeException implements HttpExceptionInterface {
        public function __construct(private int $status) { parent::__construct("HTTP $status"); }
        public function getStatusCode() { return $this->status; }
    }
}
namespace Illuminate\Support\Facades {
    class Cache {
        public static array $rows = [];
        public static function get($key) { return self::$rows[$key] ?? null; }
        public static function put($key,$value,$ttl) { self::$rows[$key]=$value; return true; }
        public static function forget($key) { unset(self::$rows[$key]); return true; }
    }
    class Listed {
        public function __construct(private array $values) {}
        public function map($fn) { return new self(array_map($fn,$this->values)); }
        public function all() { return $this->values; }
    }
    class DB {
        public static array $tables = [];
        public static function table($name) { return new Query(self::$tables[$name] ?? []); }
        public static function transactionLevel() { return 1; }
    }
    class Query {
        private array $predicates = [];
        private string $column = 'id';
        public function __construct(private array $rows) {}
        private function add($fn,$or=false) { $this->predicates[] = [$fn,$or]; return $this; }
        private function matches($row) {
            $value = null;
            foreach ($this->predicates as [$fn,$or]) {
                $next = $fn($row);
                $value = $value === null ? $next : ($or ? $value || $next : $value && $next);
            }
            return $value ?? true;
        }
        public function where($field,$value=null) {
            if ($field instanceof \Closure) {
                $q = new self([]); $field($q);
                return $this->add(fn($row) => $q->matches($row));
            }
            return $this->add(fn($row) => ($row[$field] ?? null) == $value);
        }
        public function whereNotNull($field) { return $this->add(fn($row) => isset($row[$field])); }
        private function membership($field,$values,$or) {
            if ($values instanceof self) $values = $values->pluck($values->column)->all();
            return $this->add(fn($row) => in_array($row[$field] ?? null,$values),$or);
        }
        public function whereIn($field,$values) { return $this->membership($field,$values,false); }
        public function orWhereIn($field,$values) { return $this->membership($field,$values,true); }
        public function select($column) { $this->column = $column; return $this; }
        public function pluck($column) {
            return new Listed(array_values(array_map(fn($row) => $row[$column],array_filter($this->rows,fn($row) => $this->matches($row)))));
        }
        public function lockForUpdate() { return $this; }
        public function sharedLock() { return $this; }
        public function when($condition,$fn) { return $condition ? $fn($this) : $this; }
        public function first() {
            foreach ($this->rows as $row) if ($this->matches($row)) return (object)$row;
            return null;
        }
    }
}
namespace Modules\Cargo\Entities {
    class Shipment { public int $id=9; public int $client_id=7; }
    class Client {
        public static int $customer=99;
        public static function whereKey($key) { return new self; }
        public function where(...$args) { return $this; }
        public function value($field) { return self::$customer; }
    }
}
namespace Modules\CustomerPortalApi\Services\Portal {
    class StagingDeviceGrant {
        public static function enabled(): bool { return true; }
        public static function matches($row,$user): bool {
            return $row && $row->user_id === $user->id && $row->password_binding === 'current';
        }
    }
}
namespace Modules\Cargo\Services\Mobile {
    function time() { return $GLOBALS['fixtureTime'] ?? \time(); }
    class Operator {
        public static array $operators = [];
        public function __construct(public object $user,public object $grant,public array $state,public bool $wallet=true,public ?string $deviceHash=null) {}
        public static function current(int $id,string $role): self {
            return self::$operators["$role:$id"] ?? throw new \Symfony\Component\HttpKernel\Exception\Status(403);
        }
        public function availability() { return $this->state; }
    }
    class OperatorWallet {
        public function __construct(private Operator $operator) {}
        public function checkOffer($shipment) { if (!$this->operator->wallet) throw new \Symfony\Component\HttpKernel\Exception\Status(409); }
    }
}
namespace {
    use Illuminate\Support\Facades\{Cache,DB};
    use Modules\Cargo\Entities\{Client,Shipment};
    use Modules\Cargo\Services\Mobile\{DeliveryMatching,MatchingConsent,Operator,TeamUnavailable};
    use Symfony\Component\HttpKernel\Exception\Status;

    require __DIR__.'/../../Modules/Cargo/Services/Mobile/MatchingTeam.php';
    require __DIR__.'/../../Modules/Cargo/Services/Mobile/TeamUnavailable.php';
    require __DIR__.'/../../Modules/Cargo/Services/Mobile/DeliveryMatching.php';
    require __DIR__.'/../../Modules/Cargo/Services/Mobile/MatchingConsent.php';
    $cfg=['app.key'=>'fixture','nwc_matching.fleet'=>[],'nwc_matching.enabled'=>true,
        'nwc_matching.automatic'=>true,'nwc_matching.mobile_checkins'=>true,'nwc_matching.hubs'=>[1=>['lat'=>-15.387,'lon'=>28.31]]];
    $fixtureTime=time();
    function app() {
        return new class {
            public function environment($name) { return $name==='staging'; }
            public function contains($service,$lat,$lon) {
                return $service === 'local' && $lat === -15.387 && $lon === 28.31;
            }
        };
    }
    function config($key,$default=null) { global $cfg; return $cfg[$key] ?? $default; }
    function abort_if($condition,$status,$message='') { if ($condition) throw new Status($status); }
    function abort_unless($condition,$status,$message='') { abort_if(!$condition,$status,$message); }
    $checks=0;
    function check($actual,$expected) {
        global $checks; ++$checks;
        if ($actual !== $expected) throw new \RuntimeException("Eligibility check $checks failed: ".json_encode([$actual,$expected]));
    }
    function opaque($s) { return hash_hmac('sha256',$s,'fixture'); }
    function add($role,$user,$grant,$vehicle,$device=null) {
        global $cfg;
        $cfg['nwc_matching.fleet'][$grant]=['capacity_g'=>5000,'vehicle'=>$vehicle];
        $id=opaque('grant:'.$grant);
        $device ??= 'device-'.$grant;
        Cache::$rows['courier:'.$id]=['grant'=>$grant,'user'=>$user,'scope'=>$role.'_1','revision'=>1,
            'vehicle'=>opaque('vehicle:'.$vehicle),'until'=>time()+59,'capacity'=>5000,'device'=>$device];
        DB::$tables['mobile_access_events'][]=['id'=>$grant,'user_id'=>$user];
        Operator::$operators["$role:$user"]=new Operator((object)['id'=>$user],
            (object)['id'=>$grant,'app'=>$role,'branch_id'=>1,'profile_id'=>$grant],['revision'=>1,'available'=>true],true,$device);
        if ($device!==null) DB::$tables['staging_mobile_grants'][]=['device_hash'=>$device,'role'=>$role,
            'access_version'=>$grant,'user_id'=>$user,'password_binding'=>'current'];
        $lease=MatchingConsent::start(Operator::$operators["$role:$user"],1);
        Cache::$rows['courier:'.$id]['consentId']=$lease['consentId'];
        Cache::$rows['courier:'.$id]['until']=$GLOBALS['fixtureTime']+60;
        return $id;
    }
    $matching=new DeliveryMatching;
    $snapshot=new \ReflectionMethod($matching,'selectionSnapshot');
    $select=new \ReflectionMethod($matching,'selectTeam');
    $a=add('agent',1,11,'a','device-a');
    $b=add('agent',2,12,'b');
    $d=add('driver',1,21,'d','device-d');
    $e=add('driver',3,22,'e');
    $revoked=add('agent',4,13,'r');
    unset(Operator::$operators['agent:4']);
    $alias=add('driver',5,23,'b');
    function pair($agents,$drivers,$grams=4000) {
        global $matching,$snapshot,$select;
        try {
            [$rows,$users,$vehicles]=$snapshot->invoke($matching,['agent'=>$agents,'driver'=>$drivers],1,$grams);
            return array_column($select->invoke($matching,$rows,$vehicles,1,$grams,new Shipment),'grant');
        } catch (TeamUnavailable $error) { return null; }
    }
    check(pair([$revoked,$a,$b],[$d]),[12,21]);
    check(pair([$a,$b],[$d,$e]),[11,22]);
    check(pair([$a],[$d]),null);
    check(pair([$b],[$alias]),null);
    check(pair([$b],[$alias,$e]),[12,22]);
    check(pair([$a],[$e],6000),null);
    $saved=Cache::$rows['courier:'.$a];
    foreach (['until'=>time()-1,'revision'=>2,'scope'=>'agent_2','capacity'=>1000,'vehicle'=>opaque('vehicle:wrong')] as $key=>$val) {
        Cache::$rows['courier:'.$a]=[$key=>$val]+$saved;
        check(pair([$a,$b],[$e]),[12,22]);
    }
    Cache::$rows['courier:'.$a]=$saved;
    unset(Cache::$rows['courier:'.$a]['device']);
    check(pair([$a,$b],[$e]),[12,22]);
    Cache::$rows['courier:'.$a]=$saved;
    DB::$tables['staging_mobile_grants'][0]['password_binding']='changed';
    check(pair([$a,$b],[$e]),[12,22]);
    DB::$tables['staging_mobile_grants'][0]['password_binding']='current';
    Operator::$operators['agent:1']->wallet=false;
    check(pair([$a,$b],[$e]),[12,22]);
    Operator::$operators['agent:1']->wallet=true;
    Client::$customer=1;
    check(pair([$a,$b],[$e]),[12,22]);
    Client::$customer=99;
    // Another grant of the same user, and a different user sharing B's vehicle.
    DB::$tables['mobile_access_events'][]=['id'=>77,'user_id'=>1];
    DB::$tables['mobile_assignments']=[['active_shipment'=>123,'agent_grant'=>77,'driver_grant'=>23]];
    check(pair([$a,$b],[$e]),null);
    DB::$tables['mobile_assignments']=[['active_shipment'=>null,'agent_grant'=>77,'driver_grant'=>23]];
    check(pair([$a,$b],[$e]),[11,22]);
    [$rows,$users,$vehicles]=$snapshot->invoke($matching,['agent'=>[$b],'driver'=>[$e]],1,4000);
    check($users,[2,3,5]); // B's separate vehicle alias identity is locked as well.
    Cache::$rows['courier:'.$b]['until']--;
    try { $select->invoke($matching,$rows,$vehicles,1,4000,new Shipment); check(false,true); }
    catch (TeamUnavailable $error) { check(true,true); }
    try { pair(array_map(fn($i)=>"row$i",range(1,65)),[$e]); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),503); }
    $selectionChecks=$checks;
    $op=Operator::$operators['agent:1'];
    $device=$op->deviceHash;
    $first=$saved['consentId'];
    check(MatchingConsent::capability($op),['enabled'=>true,'available'=>true,'revision'=>1]);
    check((bool)MatchingConsent::active($op,$device,$first,1,$fixtureTime),true);
    check(MatchingConsent::active($op,'wrong',$first,1,$fixtureTime),null);
    check(MatchingConsent::active($op,$device,$first,2,$fixtureTime),null);
    check(MatchingConsent::active($op,$device,$first,1,$fixtureTime-1),null);
    $other=clone $op; $other->deviceHash='another-device';
    try { MatchingConsent::start($other,1); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),409); }
    try { MatchingConsent::end($other,$first); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),409); }
    $second=MatchingConsent::start($op,1)['consentId'];
    check($first===$second,false);
    check(MatchingConsent::active($op,$device,$first,1,$fixtureTime),null);
    check(MatchingConsent::end($op,$first),['consentId'=>$first,'ended'=>true]);
    check((bool)MatchingConsent::active($op,$device,$second,1,$fixtureTime),true);
    // Selection may not reuse a retired courier row, even before its TTL.
    check(pair([$a],[$e]),null);
    $fixtureTime+=20;
    MatchingConsent::renew($op,$device,$second,1,$fixtureTime);
    check(MatchingConsent::active($op,$device,$second,1,$fixtureTime)['until'],$fixtureTime+60);
    check(MatchingConsent::end($op,$second),['consentId'=>$second,'ended'=>true]);
    check(MatchingConsent::end($op,$second),['consentId'=>$second,'ended'=>true]);
    try { MatchingConsent::renew($op,$device,$second,1,$fixtureTime); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),409); }
    $third=MatchingConsent::start($op,1)['consentId'];
    $fixtureTime+=61;
    check(MatchingConsent::active($op,$device,$third,1,$fixtureTime),null);
    try { MatchingConsent::renew($op,$device,$third,1,$fixtureTime); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),409); }
    $cfg['nwc_matching.mobile_checkins']=false;
    check(MatchingConsent::capability($op)['enabled'],false);
    try { MatchingConsent::start($op,1); check(false,true); }
    catch (Status $error) { check($error->getStatusCode(),403); }
    echo "$selectionChecks selection and ".($checks-$selectionChecks)." consent assertions passed (actual methods, stubbed cache/queries; not SQL concurrency).\n";
}
