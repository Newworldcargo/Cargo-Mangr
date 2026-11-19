<?php
namespace Modules\Fcp\Http\Controllers;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\{Rule, ValidationException};
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Services\BranchAccessService;
use Modules\Fcp\Services\FcpLedger;
use PhpOffice\PhpSpreadsheet\{Spreadsheet, Writer\Xlsx, Cell\DataType};
class FcpController extends Controller
{
    public function __construct(private FcpLedger $ledger) {}
    private function authorizeAction(Request $r, string $action = 'view'): void
    {
        abort_unless($this->ledger->allowed($r->user()) && $this->ledger->allowed($r->user(),$action),403);
    }
    private function branches($user) { return Branch::whereIn('id', app(BranchAccessService::class)->branchIdsFor($user))->orderBy('name')->get(); }
    private function filtered(Request $r)
    {
        $r->validate(['q'=>'nullable|string|max:100','route'=>['nullable',Rule::in(['Dubai','China'])],'status'=>['nullable',Rule::in(['pending','paid'])],'from'=>'nullable|date_format:Y-m-d','until'=>'nullable|date_format:Y-m-d|after_or_equal:from','currency'=>'nullable|string|size:3']);
        $q = $this->ledger->query($r->user());
        foreach (['route','status','currency'] as $field) if ($r->filled($field)) $q->where($field,$r->$field);
        if ($r->filled('from')) $q->where('created_at','>=',$r->from.' 00:00:00');
        if ($r->filled('until')) $q->where('created_at','<',\Carbon\Carbon::parse($r->until)->addDay()->startOfDay());
        if ($r->filled('q')) {
            $term='%'.addcslashes(trim($r->q),'%_\\').'%';
            $q->where(fn($q)=>$q->where('client_name','like',$term)->orWhere('supplier_name','like',$term)->orWhere('invoice_reference','like',$term)->orWhere('payment_reference','like',$term)->orWhere('id',(int)preg_replace('/^FCP-/i','',trim($r->q))));
        }
        return $q;
    }
    public function index(Request $r)
    {
        $this->authorizeAction($r);
        $query=$this->filtered($r);
        $summary=(clone $query)->select('currency')->selectRaw('COUNT(*) as count, SUM(amount) as amount, SUM(handling_fee) as fee, SUM(total_funds) as total')->groupBy('currency')->get();
        $records=$query->orderByDesc('id')->paginate(25)->withQueryString();
        return view('fcp::index',['records'=>$records,'summary'=>$summary,'settings'=>DB::table('fcp_settings')->find(1),'ledger'=>$this->ledger]);
    }
    public function create(Request $r)
    {
        $this->authorizeAction($r,'create');
        return view('fcp::create',['branches'=>$this->branches($r->user()),'currencies'=>DB::table('currencies')->where('status',1)->orderBy('code')->pluck('code'),'settings'=>DB::table('fcp_settings')->find(1),'requestKey'=>Str::uuid(),'fx'=>$this->ledger->rates(),'branchCurrencies'=>$this->branches($r->user())->mapWithKeys(fn($branch)=>[$branch->id=>app(BranchAccessService::class)->currencyFor(null,$branch,true)])->all()]);
    }
    public function store(Request $r)
    {
        $this->authorizeAction($r,'create');
        $data=$r->validate(['request_key'=>'required|uuid','branch_id'=>['required','integer',Rule::in($this->branches($r->user())->pluck('id')->all())],'client_name'=>'required|string|max:160','supplier_name'=>'required|string|max:160','route'=>['required',Rule::in(['Dubai','China'])],'currency'=>['required',Rule::exists('currencies','code')->where('status',1)],'supplier_currency'=>['required',Rule::exists('currencies','code')->where('status',1)],'expected_rate'=>['required','numeric','gt:0','regex:/^\d{1,12}(\.\d{1,12})?$/D'],'amount'=>['required','regex:/^\d{1,10}(\.\d{1,2})?$/D'],'invoice_reference'=>'nullable|string|max:100','notes'=>'nullable|string|max:2000','settings_version'=>'required|integer']);
        $id=DB::transaction(function() use($r,$data) {
            $settings=DB::table('fcp_settings')->where('id',1)->lockForUpdate()->first();
            $existing=DB::table('fcp_transactions')->where('request_key',$data['request_key'])->first();
            if ($existing) {
                abort_unless($this->ledger->query($r->user())->where('id',$existing->id)->exists() && (int)$existing->created_by===(int)$r->user()->id,403);
                foreach (['branch_id','client_name','supplier_name','route','currency','supplier_currency','invoice_reference','notes'] as $field) {
                    if ((string)($data[$field]??'') !== (string)($existing->$field??'')) throw ValidationException::withMessages(['request_key'=>'This form was already saved with different details. Open the saved transaction or start a new one.']);
                }
                if (bccomp($data['amount'],(string)$existing->amount,2)!==0) throw ValidationException::withMessages(['amount'=>'This form was already saved with a different amount. Start a new transaction.']);
                return $existing->id;
            }
            if ((int)$settings->version !== (int)$data['settings_version']) throw ValidationException::withMessages(['amount'=>'The handling fee changed. Reload and review the new total before saving.']);
            $fx=$this->ledger->exchange($data['currency'],$data['supplier_currency']);
            if (bccomp((string)$data['expected_rate'],$fx['exchange_rate'],12)!==0) throw ValidationException::withMessages(['supplier_currency'=>'The exchange rate changed. Reload and review the converted amount before saving.']);
            unset($data['settings_version'],$data['expected_rate']);
            $data=array_merge($data,$fx,['supplier_amount'=>$this->ledger->convert($data['amount'],$fx['exchange_rate'])]);
            $values=array_merge($data,$this->ledger->calculate($data['amount'],(int)$settings->fee_bps),['created_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);
            $id=DB::table('fcp_transactions')->insertGetId($values);
            $this->ledger->event($r->user(),$id,'created',$values);
            return $id;
        });
        return redirect()->route('fcp.show',$id)->with('success','FCP transaction saved. Supplier payment is pending.');
    }
    public function show(Request $r,int $id)
    {
        $this->authorizeAction($r);
        $record=$this->ledger->query($r->user())->where('id',$id)->first(); abort_unless($record,404);
        $events=DB::table('fcp_events')->leftJoin('users','users.id','=','fcp_events.actor_id')->where('transaction_id',$id)->orderByDesc('fcp_events.id')->get(['fcp_events.*','users.name as actor']);
        return view('fcp::show',['record'=>$record,'events'=>$events,'ledger'=>$this->ledger]);
    }
    public function paid(Request $r,int $id)
    {
        $this->authorizeAction($r,'confirm-paid');
        $data=$r->validate(['version'=>'required|integer','confirmed'=>'accepted','received_at'=>'required|date_format:Y-m-d\TH:i|before_or_equal:now','payment_reference'=>'required|string|max:160']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status==='paid') return;
            $date=\Carbon\Carbon::parse($data['received_at']);
            DB::table('fcp_transactions')->where('id',$id)->update(['status'=>'paid','received_at'=>$date,'payment_reference'=>$data['payment_reference'],'paid_by'=>$r->user()->id,'version'=>$row->version+1,'updated_at'=>now()]);
            $this->ledger->event($r->user(),$id,'supplier_received',['previous_status'=>$row->status,'received_at'=>$date->toDateTimeString(),'reference'=>$data['payment_reference'],'amount'=>$row->supplier_amount,'currency'=>$row->supplier_currency]);
        });
        return back()->with('success','Paid — full receipt by the supplier has been recorded.');
    }
    public function fee(Request $r,int $id)
    {
        $this->authorizeAction($r,'supervise');
        $data=$r->validate(['version'=>'required|integer','fee_percent'=>['required','numeric','between:0,100','regex:/^\d{1,3}(\.\d{1,2})?$/D'],'reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status==='paid') throw ValidationException::withMessages(['fee_percent'=>'Paid transactions are locked.']);
            $values=$this->ledger->calculate($row->amount,(int)round((float)$data['fee_percent']*100));
            DB::table('fcp_transactions')->where('id',$id)->update(array_merge($values,['version'=>$row->version+1,'updated_at'=>now()]));
            $this->ledger->event($r->user(),$id,'fee_changed',['before'=>['fee_bps'=>$row->fee_bps,'handling_fee'=>$row->handling_fee,'total_funds'=>$row->total_funds],'after'=>$values,'reason'=>$data['reason']]);
        });
        return back()->with('success','Handling fee and total updated.');
    }
    public function reopen(Request $r,int $id)
    {
        $this->authorizeAction($r,'supervise');
        $data=$r->validate(['version'=>'required|integer','reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$id,$data){
            $row=$this->ledger->lock($r->user(),$id,(int)$data['version']);
            if ($row->status!=='paid') throw ValidationException::withMessages(['reason'=>'Only paid transactions can be reopened.']);
            $this->ledger->event($r->user(),$id,'reopened',['reason'=>$data['reason'],'previous_payment_reference'=>$row->payment_reference,'previous_received_at'=>$row->received_at,'previous_paid_by'=>$row->paid_by]);
            DB::table('fcp_transactions')->where('id',$id)->update(['status'=>'pending','paid_by'=>null,'received_at'=>null,'payment_reference'=>null,'version'=>$row->version+1,'updated_at'=>now()]);
        });
        return back()->with('success','Reopened. The previous confirmation remains in the history.');
    }
    public function settings(Request $r)
    {
        $this->authorizeAction($r,'supervise');
        $data=$r->validate(['version'=>'required|integer','fee_percent'=>['required','numeric','between:0,100','regex:/^\d{1,3}(\.\d{1,2})?$/D'],'reason'=>'required|string|min:5|max:500']);
        DB::transaction(function()use($r,$data){
            $row=DB::table('fcp_settings')->where('id',1)->lockForUpdate()->first();
            if ((int)$row->version!==(int)$data['version']) throw ValidationException::withMessages(['version'=>'The default fee changed. Reload before trying again.']);
            $bps=(int)round((float)$data['fee_percent']*100);
            DB::table('fcp_settings')->where('id',1)->update(['fee_bps'=>$bps,'version'=>$row->version+1,'updated_at'=>now()]);
            $this->ledger->event($r->user(),null,'default_fee_changed',['before'=>$row->fee_bps,'after'=>$bps,'reason'=>$data['reason']]);
        });
        return back()->with('success','Default fee updated for new transactions only.');
    }
    public function publicRate(Request $r)
    {
        $settings=DB::table('fcp_settings')->find(1);
        $response=response()->json(array_merge(['fee_bps'=>(int)$settings->fee_bps,'version'=>(int)$settings->version,'routes'=>['Dubai','China']],$this->ledger->rates()))->header('Cache-Control','no-store')->header('Vary','Origin');
        if (in_array($r->header('Origin'),['https://www.newworldcargo.com','https://newworldcargo.com','https://app.newworldcargo.com'],true)) $response->header('Access-Control-Allow-Origin',$r->header('Origin'));
        return $response;
    }
    public function export(Request $r)
    {
        $this->authorizeAction($r,'export');
        $query=$this->filtered($r);
        if ((clone $query)->count()>10000) throw ValidationException::withMessages(['from'=>'Choose a shorter date range to export up to 10,000 transactions at a time.']);
        $book=new Spreadsheet(); $sheet=$book->getActiveSheet(); $sheet->setTitle('FCP transactions');
        $sheet->fromArray(['Reference','Created','Branch ID','Client','Supplier','Route','Currency','Amount','Handling %','Handling fee','Total funds','Status','Invoice reference','Supplier received at','Payment reference','Confirmed by user ID','Supplier currency','Supplier amount','Exchange rate'],null,'A1');
        $line=2;
        foreach($query->orderBy('id')->cursor() as $row) {
            $values=['FCP-'.$row->id,$row->created_at,$row->branch_id,$row->client_name,$row->supplier_name,$row->route,$row->currency,$row->amount,$row->fee_bps/100,$row->handling_fee,$row->total_funds,$row->status,$row->invoice_reference,$row->received_at,$row->payment_reference,$row->paid_by,$row->supplier_currency,$row->supplier_amount,$row->exchange_rate];
            foreach($values as $i=>$value) $sheet->setCellValueExplicitByColumnAndRow($i+1,$line,$value??'',in_array($i,[7,8,9,10,17,18],true)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
            $line++;
        }
        $sheet->freezePane('A2'); $sheet->setAutoFilter('A1:S'.max(1,$line-1)); $sheet->getStyle('A1:S1')->getFont()->setBold(true);
        if($line>2) $sheet->getStyle('H2:K'.($line-1))->getNumberFormat()->setFormatCode('0.00');
        foreach(range('A','S') as $col) $sheet->getColumnDimension($col)->setWidth(22);
        $this->ledger->event($r->user(),null,'exported',['filters'=>$r->only(['q','route','status','currency','from','until']),'rows'=>$line-2]);
        return response()->streamDownload(function()use($book){ (new Xlsx($book))->save('php://output'); $book->disconnectWorksheets(); },'FCP-transactions-'.now()->format('Y-m-d').'.xlsx',['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
