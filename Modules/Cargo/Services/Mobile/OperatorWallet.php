<?php

namespace Modules\Cargo\Services\Mobile;

use Illuminate\Support\Facades\DB;
use Modules\CustomerPortalApi\Services\PaymentAttemptGuard;

/** Separate ZMW balances per identity and app. Writers hold the operator's user row lock. */
final class OperatorWallet
{
    public readonly int $user;
    public readonly string $role;
    public readonly ?object $terms;
    public readonly array $rules;

    public function __construct(private Operator $operator)
    {
        $this->user = $operator->user->id;
        $this->role = $operator->grant->app;
        $this->terms = $this->scope('operator_terms')->where('status','approved')->latest('id')->first();
        $this->rules = $this->terms ? json_decode($this->terms->rules, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    private function scope(string $table)
    {
        return DB::table($table)->where('user_id', $this->user)->where('role', $this->role);
    }

    public function entries()
    {
        return $this->scope('operator_entries');
    }

    public function statement(?int $before, int $limit)
    {
        $latest = DB::table('operator_settlement_cases as sc')
            ->select('sc.id')->whereColumn('sc.entry_id','operator_entries.id')
            ->orderByRaw('CASE WHEN sc.open_entry IS NULL THEN 1 ELSE 0 END')
            ->latest('sc.created_at')->latest('sc.id')->limit(1);
        $rows = $this->entries()->when($before, fn ($q) => $q->where('id','<',$before))
            ->latest('id')->limit($limit)->select(['id','kind','reference','amount_minor as amountMinor','created_at as createdAt'])
            ->selectSub($latest,'caseId')->get();
        $cases = DB::table('operator_settlement_cases')->whereIn('id',$rows->pluck('caseId')->filter())
            ->get(['id','kind','status'])->keyBy('id');
        foreach ($rows as $row) {
            $row->settlement = $cases->get($row->caseId);
            unset($row->caseId);
        }
        return $rows;
    }

    private function dayEnd()
    {
        $now = now('Africa/Lusaka');
        $end = $now->copy()->setTimeFromTimeString($this->rules['cutoff'].':00');
        return ($end->lte($now) ? $end->addDay() : $end)->utc();
    }

    public function summary(): array
    {
        if (!$this->terms) {
            $type = $this->operator->grant->engagement ?? null;
            $allowed = $type !== 'external';
            return ['mode'=>$type === 'internal' ? 'exempt' : 'unconfigured', 'canGoOnline'=>$allowed,
                'eligible'=>$allowed, 'reasonCode'=>$allowed ? null : 'TERMS_REVIEW'];
        }
        $totals = $this->entries()->selectRaw("SUM(CASE WHEN kind IN ('commission_pending','commission_reversal') THEN 0 ELSE amount_minor END) AS balance,
            SUM(CASE WHEN kind IN ('commission_pending','commission_reversal') THEN amount_minor ELSE 0 END) AS pending, MAX(covered_until) AS coverage")->first();
        $reserved = (int) DB::table('operator_work_terms as w')->join('mobile_assignments as a','a.id','=','w.assignment_id')
            ->where('w.user_id',$this->user)->where('w.role',$this->role)->whereNotNull('a.active_shipment')
            ->where(fn ($q) => $q->whereNull('a.expires_at')->orWhere('a.expires_at','>',now()))->sum('w.fee_minor');
        $available = (int) $totals->balance - $reserved;
        $r = $this->rules;
        $daily = $r['mode'] === 'daily';
        $due = $daily && (!$totals->coverage || $totals->coverage <= now('UTC')->toDateTimeString());
        $charge = $due ? $r['fee'] : 0;
        $need = $r['minimum'] + $charge + ($r['mode'] === 'fixed' ? $r['fee'] : 0);
        $short = max(0, $need - $available);
        $stale = $this->terms->grant_id != $this->operator->grant->id;
        $reason = $stale ? 'TERMS_REVIEW' : ($short ? 'FLOAT_REQUIRED' : ($due ? 'DAILY_CONFIRMATION' : null));
        return ['currency'=>'ZMW','termsId'=>$this->terms->id,'mode'=>$r['mode'],'engagement'=>$r['engagement'],
            'availableMinor'=>$available,'reservedMinor'=>$reserved,'pendingCommissionMinor'=>(int) $totals->pending,
            'minimumMinor'=>$r['minimum'],'shortfallMinor'=>$short,'lowBalance'=>$available < $r['alert'],
            'feeMinor'=>$r['fee'],'feeBps'=>$r['fee_bps'],'dailyDueMinor'=>$charge,
            'fixedCommissionMinor'=>$r['commission'],'commissionBps'=>$r['commission_bps'],
            'confirmUntil'=>$due ? $this->dayEnd()->toIso8601String() : null,
            'coveredUntil'=>$totals->coverage ? str_replace(' ', 'T', $totals->coverage).'Z' : null,
            'canGoOnline'=>!$stale && !$short,'eligible'=>$reason === null,'reasonCode'=>$reason,
            'topUpMinMinor'=>$r['topup_min'],'topUpMaxMinor'=>$r['topup_max']];
    }

    private function confirmsFee(array $confirmation, int $fee): bool
    {
        foreach (['termsId'=>(int) $this->terms->id, 'feeMinor'=>$fee] as $key=>$expected) {
            $value = $confirmation[$key] ?? null;
            if ((!is_int($value) && !is_string($value)) || (string) $value !== (string) $expected) {
                return false;
            }
        }
        return true;
    }

    public function online(array $confirmation): void
    {
        $state = $this->summary();
        abort_unless($state['canGoOnline'],409,$state['reasonCode'] ?? 'FLOAT_REQUIRED');
        if (empty($state['dailyDueMinor'])) return;
        abort_unless($this->confirmsFee($confirmation, $state['dailyDueMinor'])
            && ($confirmation['confirmUntil'] ?? null) === $state['confirmUntil'], 409, 'DAILY_CONFIRMATION');
        $end = \Illuminate\Support\Carbon::parse($state['confirmUntil'])->utc();
        $this->entries()->insert(['user_id'=>$this->user,'role'=>$this->role,'terms_id'=>$this->terms->id,
            'reference'=>"daily:$this->user:$this->role:".$end->timestamp,'amount_minor'=>-$state['dailyDueMinor'],
            'covered_until'=>$end->toDateTimeString(),'kind'=>'daily','created_at'=>now()]);
    }

    /** One balance calculation and one booking query for an entire list page. */
    public function quotes(array $shipments): array
    {
        if (!$this->terms || !$shipments) return [];
        $state = $this->summary();
        $amounts = $this->rules['fee_bps'] || $this->rules['commission_bps']
            ? DB::table('online_booking_requests')->whereIn('shipment_id',$shipments)->where('currency','ZMW')
                ->where('service','local')->pluck('quoted_amount','shipment_id') : [];
        $fares = app()->environment('staging') && $this->role === 'agent' && $this->rules['engagement'] === 'external'
            ? DB::table('local_rider_fares as f')->join('shipments as s','s.id','=','f.shipment_id')
                ->whereIn('f.shipment_id',$shipments)->whereNull('s.captain_id')->whereNull('f.settled_at')
                ->get(['f.*','s.paid'])->keyBy('shipment_id') : [];
        $quotes = [];
        foreach ($shipments as $id) {
            if ($fare = $fares[$id] ?? null) {
                $hold = $fare->allow_direct && !$fare->paid ? (int)$fare->share_minor : 0;
                $reason = $state['reasonCode'];
                if (!$reason && $state['availableMinor'] < $hold + $this->rules['minimum']) $reason = 'FLOAT_REQUIRED';
                $quotes[$id] = ['termsId'=>(int)$this->terms->id,'currency'=>'ZMW','feeMinor'=>$hold,
                    'basisMinor'=>(int)$fare->amount_minor,'commissionMinor'=>$fare->amount_minor-$fare->share_minor,
                    'reasonCode'=>$reason,'platformShareMinor'=>(int)$fare->share_minor];
                continue;
            }
            $quotes[$id] = $this->calculate($state, PaymentAttemptGuard::minorUnits($amounts[$id] ?? null));
        }
        return $quotes;
    }

    private function quote(int $shipment): array
    {
        return $this->quotes([$shipment])[$shipment] ?? [];
    }

    private function calculate(array $state, ?int $basis): array
    {
        $r = $this->rules;
        $fee = $r['mode'] === 'fixed' ? $r['fee'] : intdiv(($basis ?? 0) * $r['fee_bps'] + 5000,10000);
        $commission = $r['commission'] + intdiv(($basis ?? 0) * $r['commission_bps'] + 5000,10000);
        $reason = $state['reasonCode'];
        if (!$reason && ($r['fee_bps'] || $r['commission_bps']) && !$basis) $reason = 'LOCAL_QUOTE_REQUIRED';
        if (!$reason && $state['availableMinor'] < $fee + $r['minimum']) $reason = 'FLOAT_REQUIRED';
        return ['termsId'=>$this->terms->id,'currency'=>'ZMW','feeMinor'=>$fee,'commissionMinor'=>$commission,
            'basisMinor'=>$basis,'reasonCode'=>$reason];
    }

    public function checkOffer(int $shipment): void
    {
        $reason = $this->terms ? $this->quote($shipment)['reasonCode'] : $this->summary()['reasonCode'];
        abort_if($reason !== null,409,$reason ?? '');
    }

    public function accept(object $job, array $confirmation): void
    {
        if (!$this->terms) return;
        $q = $this->quote($job->shipment_id);
        abort_if($q['reasonCode'] !== null,409,$q['reasonCode'] ?? '');
        if ($q['feeMinor']) {
            abort_unless($this->confirmsFee($confirmation, $q['feeMinor']),409,'FLOAT_CONFIRMATION');
        }
        DB::table('operator_work_terms')->insert(['assignment_id'=>$job->id,'user_id'=>$this->user,'role'=>$this->role,
            'terms_id'=>$this->terms->id,'basis_minor'=>$q['basisMinor'],'fee_minor'=>$q['feeMinor'],
            'commission_minor'=>$q['commissionMinor'],'created_at'=>now()]);
        if (!$this->summary()['eligible']) {
            $this->operator->setAvailability(false,$this->operator->availability()['revision']);
        }
    }

    public static function delivered(int $assignment): void
    {
        foreach (DB::table('operator_work_terms')->where('assignment_id',$assignment)->get() as $row) {
            foreach (['delivery'=>-$row->fee_minor,'commission_pending'=>$row->commission_minor] as $kind=>$amount) {
                if (!$amount) continue;
                DB::table('operator_entries')->insert(['user_id'=>$row->user_id,'role'=>$row->role,'terms_id'=>$row->terms_id,
                    'kind'=>$kind,'amount_minor'=>$amount,'reference'=>$kind.':'.$row->id,'created_at'=>now()]);
            }
        }
    }
}
