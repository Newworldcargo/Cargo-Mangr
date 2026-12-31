<?php
// Standalone, deliberately database-free test of the actual service method.
// Fakes simulate two requests arriving in either order at a locked draft.
// Run real Laravel feature test and MariaDB concurrency separately.
namespace Fixture {
    class Query {
        private array $filters=[];
        public function __construct(private string $model) {}
        public function where($key,$value) {$this->filters[$key]=$value;return $this;}
        public function whereKey($id) {return $this->where('id',$id);}
        public function lockForUpdate() {
            if ($this->model===\Modules\CustomerPortalApi\Models\PortalShipmentDraft::class)
                \Illuminate\Support\Facades\DB::$locked=true;
            return $this;
        }
        public function first() {
            foreach ($this->model::$rows as $row) {
                foreach($this->filters as $k=>$v) if ((string)($row->$k??'')!==(string)$v) continue 2;
                return $row;
            }
            return null;
        }
        public function firstOrFail() {return $this->first() ?? throw new \RuntimeException('not found');}
    }
    #[\AllowDynamicProperties]
    class Model {
        public static array $rows=[];
        public function __construct(array $attributes) {foreach($attributes as $key=>$value)$this->$key=$value;}
        public static function where($key,$value) {return (new Query(static::class))->where($key,$value);}
        public function save() {static::$rows[$this->id]=$this;}
    }
}
namespace Illuminate\Support\Facades {
    class DB {
        static bool $locked=false;
        public static function transaction($work,$tries=1) {
            self::$locked=false;try{return $work();}finally{self::$locked=false;}
        }
    }
}
namespace Illuminate\Support {
    class Str {public static function random($length) {return str_repeat('x',$length);}}
}
namespace Modules\Cargo\Entities {
    class Branch extends \Fixture\Model {}
    class Client extends \Fixture\Model {}
    class OnlineBookingRequest extends \Fixture\Model {
        public static array $rows=[];
        public static function create($attributes) {
            if(!\Illuminate\Support\Facades\DB::$locked) throw new \RuntimeException('write without draft lock');
            $model=new self(['id'=>count(self::$rows)+1]+$attributes);$model->save();return $model;
        }
    }
}
namespace Modules\CustomerPortalApi\Models {
    class PortalQuote extends \Fixture\Model {}
    class PortalShipmentDraft extends \Fixture\Model {public static array $rows=[];}
}
namespace {
    use Modules\Cargo\Entities\{Client,Branch,OnlineBookingRequest};
    use Modules\CustomerPortalApi\Models\PortalShipmentDraft;
    use Modules\Cargo\Services\OnlineBookingService;
    function collect(array $rows) {return new class($rows) {
        function __construct(private array $rows){}
        function sum($fn) {return array_sum(array_map($fn,$this->rows));}
    };}
    function now(){return 'fixture-time';}
    function config($key,$default=null){return $default;}
    require __DIR__.'/../../Modules/Cargo/Services/OnlineBookingService.php';
    $client=new Client(['id'=>91,'name'=>'Fixture','responsible_mobile'=>'+260971000000']);
    $other=new Client(['id'=>92]);
    $branch=new Branch(['id'=>4]);
    $payload=['version'=>1,'service'=>'custom','form'=>['pickup'=>'A','destination'=>'B','recipient'=>'Fixture','phone'=>'+260971000000']];
    $cargo=[['name'=>'box','quantity'=>2,'weight'=>3.0]];
    $service=new OnlineBookingService;
    $draft=function($id,$revision=1,$status='draft',$owner=91) {
        $d=new PortalShipmentDraft(['id'=>$id,'client_id'=>$owner,'status'=>$status,'revision'=>$revision,'online_booking_id'=>null]);
        $d->save();return $d;
    };
    $checks=0;
    $assert=function($truth,$label)use(&$checks){if(!$truth)throw new RuntimeException($label);$checks++;};
    $submit=fn($d,$rev,$c=null)=>$service->createFromPortalDraft($d,$c??$client,$branch,$payload,$cargo,null,$rev);
    $d=$draft(1);
    $one=$submit($d,1);
    $assert($one->total_weight===6.0 && $d->status==='submitted' && $d->revision===2,'atomic link and weight');
    for($i=0;$i<100;$i++)$assert($submit($d,1)->id===$one->id,'same-draft replay');
    $assert(count(OnlineBookingRequest::$rows)===1,'one booking');
    foreach ([[$draft(2,2),1,$client],[$draft(3,1,'deleted'),1,$client],[$draft(4),1,$other]] as [$candidate,$rev,$actor]) {
        try {$submit($candidate,$rev,$actor);throw new LogicException('unexpected creation');}
        catch (DomainException|RuntimeException $e){$assert(count(OnlineBookingRequest::$rows)===1,'stale/deleted/foreign owner rejected');}
    }
    $d2=$draft(5);
    $assert($submit($d2,1)->id!==$one->id,'distinct intended draft is not collapsed');
    $assert(count(OnlineBookingRequest::$rows)===2,'two explicitly distinct bookings');
    echo "PASS $checks service replay assertions (stubbed rows/locks; not database concurrency)\n";
}
