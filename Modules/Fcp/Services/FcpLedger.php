<?php
namespace Modules\Fcp\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Services\BranchAccessService;
class FcpLedger
{
    public function allowed($user, string $action = 'view'): bool
    {
        return $user && !in_array((int)$user->role, [4,5], true) && (app(BranchAccessService::class)->isTopAdmin($user) || $user->can($action.'-fcp'));
    }
    public function query($user)
    {
        return app(BranchAccessService::class)->isTopAdmin($user) ? DB::table('fcp_transactions') : DB::table('fcp_transactions')->whereIn('branch_id', app(BranchAccessService::class)->branchIdsFor($user));
    }
    public function calculate(string $amount, int $bps): array
    {
        if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/D', $amount) || $bps < 0 || $bps > 10000) {
            throw ValidationException::withMessages(['amount'=>'Enter a valid amount with up to two decimal places.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');
        $minor = (int)$whole * 100 + (int)str_pad($fraction, 2, '0');
        if ($minor < 1) throw ValidationException::withMessages(['amount'=>'Enter an amount greater than zero.']);
        $fee = intdiv($minor * $bps + 5000, 10000);
        return ['amount'=>$this->decimal($minor), 'handling_fee'=>$this->decimal($fee), 'total_funds'=>$this->decimal($minor+$fee), 'fee_bps'=>$bps];
    }
    public function exchange(string $from, string $to, ?array $stored = null): array
    {
        $read = fn($a,$b) => $stored !== null ? ($stored[$a.'/'.$b] ?? null) : DB::table('currency_exchange_rates')->where('from_currency',$a)->where('to_currency',$b)->value('exchange_rate');
        $rate='1.000000000000'; $sources=[];
        if ($from !== $to) {
            $direct=$read($from,$to); $inverse=$read($to,$from);
            if (is_numeric($direct) && bccomp((string)$direct,'0',12)>0) { $rate=bcadd((string)$direct,'0',12); $sources=[$from.'/'.$to=>(string)$direct]; }
            elseif (is_numeric($inverse) && bccomp((string)$inverse,'0',12)>0) { $rate=bcdiv('1',(string)$inverse,12); $sources=[$to.'/'.$from=>(string)$inverse]; }
            elseif ($from!=='USD' && $to!=='USD' && ($a=$read('USD',$from))>0 && ($b=$read('USD',$to))>0) { $rate=bcdiv((string)$b,(string)$a,12); $sources=['USD/'.$from=>(string)$a,'USD/'.$to=>(string)$b]; }
            else throw ValidationException::withMessages(['supplier_currency'=>'No exchange rate is configured for these currencies. Ask a supervisor to update currency settings.']);
        }
        if (bccomp($rate,'0',12)<=0) throw ValidationException::withMessages(['supplier_currency'=>'The exchange rate is not valid.']);
        return ['exchange_rate'=>$rate,'fx_snapshot'=>json_encode(['from'=>$from,'to'=>$to,'sources'=>$sources],JSON_THROW_ON_ERROR)];
    }
    public function convert(string $amount,string $rate): string
    {
        $result=bcadd(bcmul($amount,$rate,18),'0.005',2);
        if (bccomp($result,'0',2)<=0 || bccomp($result,'99999999999999.99',2)>0) throw ValidationException::withMessages(['amount'=>'The converted supplier amount is outside the supported range.']);
        return $result;
    }
    public function rates(): array
    {
        $currencies=DB::table('currencies')->where('status',1)->orderBy('code')->pluck('code'); $rates=[];
        $stored=DB::table('currency_exchange_rates')->get()->mapWithKeys(fn($row)=>[$row->from_currency.'/'.$row->to_currency=>(string)$row->exchange_rate])->all();
        foreach($currencies as $from) foreach($currencies as $to) {
            try { $rates[$from][$to]=$this->exchange($from,$to,$stored)['exchange_rate']; }
            catch(ValidationException $e) { $rates[$from][$to]=null; }
        }
        return ['currencies'=>$currencies->all(),'rates'=>$rates];
    }
    private function decimal(int $minor): string { return intdiv($minor,100).'.'.str_pad((string)($minor%100),2,'0',STR_PAD_LEFT); }
    public function event($user, ?int $id, string $event, array $details): void
    {
        DB::table('fcp_events')->insert(['transaction_id'=>$id,'actor_id'=>$user->id,'event'=>$event,'details'=>json_encode($details, JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }
    public function lock($user, int $id, int $version)
    {
        $row = $this->query($user)->where('id',$id)->lockForUpdate()->first();
        abort_unless($row,404);
        if ((int)$row->version !== $version) throw ValidationException::withMessages(['version'=>'This transaction changed. Reload it before continuing.']);
        return $row;
    }
}
