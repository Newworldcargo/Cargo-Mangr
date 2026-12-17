<?php
namespace Modules\Fcp\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Services\BranchAccessService;
class FcpLedger
{
    public static function transactionReference(object $record): string
    {
        return $record->transaction_number ?? 'FCP-'.$record->id;
    }

    public function insertTransaction(array $values): int
    {
        return DB::transaction(function () use ($values) {
            $settings = DB::table('fcp_settings')->where('id', 1)->lockForUpdate()->first();
            $next = (int) $settings->next_transaction_number;
            $id = DB::table('fcp_transactions')->insertGetId(['transaction_number' => 'LUN'.$next] + $values);
            DB::table('fcp_settings')->where('id', 1)->update(['next_transaction_number' => $next + 1]);

            return $id;
        });
    }
    public function allowed($user, string $action = 'view'): bool
    {
        return $user && !in_array((int)$user->role, [4,5], true) && (app(BranchAccessService::class)->isTopAdmin($user) || $user->can($action.'-fcp'));
    }

    public function canOverrideFee($user): bool
    {
        return $this->allowed($user) && $user->checkPermissionTo('edit-handling-fee-fcp', 'web');
    }

    public function canEditExchangeRates($user): bool
    {
        return $this->allowed($user)
            && ($this->allowed($user, 'edit-exchange-rates') || $this->allowed($user, 'supervise'));
    }
    public function query($user)
    {
        $query = self::activeTransactions();
        $access = app(BranchAccessService::class);
        return $access->isTopAdmin($user) ? $query : $query->whereIn('branch_id', $access->branchIdsFor($user));
    }

    public static function activeTransactions()
    {
        return DB::table('fcp_transactions')->where('status', '<>', 'deleted');
    }

    public function canMaintain($user, object $record): bool
    {
        return $this->allowed($user, 'supervise')
            || ($this->allowed($user, 'create') && (int) $record->created_by === (int) $user->id);
    }

    public function canChangeTerms(object $record): bool
    {
        if ($record->status !== 'pending' || $record->funded_at || $record->customer_request_id) return false;

        return !($record->supplier_receipt_count ?? DB::table('fcp_events')
            ->where('transaction_id', $record->id)->where('event', 'supplier_received')->exists());
    }

    public function withSupplierReceiptCount($query)
    {
        return $query->select('fcp_transactions.*')->selectSub(
            DB::table('fcp_events')->whereColumn('transaction_id', 'fcp_transactions.id')
                ->where('event', 'supplier_received')->selectRaw('COUNT(*)'),
            'supplier_receipt_count'
        );
    }

    public function priceTransfer(array $data, array $fx, int $bps): array
    {
        if (($data['amount_basis'] ?? 'send') === 'send') {
            return $this->calculateSendBill($data['amount'], $fx['exchange_rate'], $bps) + $fx;
        }
        $payout = bcadd($data['receiving_amount'], '0', 2);
        $snapshot = json_decode($fx['fx_snapshot'], true, 512, JSON_THROW_ON_ERROR);
        $snapshot['amount_basis'] = 'receive';
        if ($data['currency'] !== $data['supplier_currency']) {
            $snapshot['rounding'] = 'usd_first';
            $bill = $this->calculatePayoutBill($payout, $snapshot['sources']['USD/'.$data['currency']] ?? '1',
                $snapshot['sources']['USD/'.$data['supplier_currency']] ?? '1', $bps);
        } else {
            $bill = $this->calculate($payout, $bps);
        }
        $fx['fx_snapshot'] = json_encode($snapshot, JSON_THROW_ON_ERROR);

        return $bill + $fx + ['supplier_amount' => $payout];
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
        $rate = '1.000000000000';
        $sources = [];
        if ($from !== $to) {
            $stored ??= $this->baseRates(DB::table('fcp_settings')->find(1));
            $usdRates = ['USD' => '1'] + $stored;
            $fromRate = $usdRates[$from] ?? null;
            $toRate = $usdRates[$to] ?? null;
            if ($fromRate === null || $toRate === null || bccomp($fromRate, '0', 12) <= 0 || bccomp($toRate, '0', 12) <= 0) {
                throw ValidationException::withMessages(['supplier_currency' => 'No FCP exchange rate is configured for these currencies. Ask an FCP supervisor to update the rates.']);
            }

            $rate = bcdiv($toRate, $fromRate, 12);
            foreach ([$from, $to] as $code) {
                if ($code !== 'USD') $sources['USD/'.$code] = $usdRates[$code];
            }
        } elseif ($from !== 'USD') {
            $stored ??= $this->baseRates(DB::table('fcp_settings')->find(1));
            if (isset($stored[$from])) $sources['USD/'.$from] = $stored[$from];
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

    public function calculatePayoutBill(string $payout, string $sendingPerUsd, string $receivingPerUsd, int $bps): array
    {
        $usd = $this->payoutAmountsInUsd($payout, $receivingPerUsd, $bps);
        $principal = bcadd(bcmul($usd['amount'], $sendingPerUsd, 3), '0.005', 2);
        if (bccomp($principal, '0', 2) <= 0 || bccomp($principal, '9999999999.99', 2) > 0) {
            throw ValidationException::withMessages(['receiving_amount' => 'The equivalent sending amount is outside the supported range.']);
        }
        $total = bcadd(bcmul($usd['total_funds'], $sendingPerUsd, 3), '0.005', 2);

        return [
            'amount' => $principal,
            'handling_fee' => bcsub($total, $principal, 2),
            'total_funds' => $total,
            'fee_bps' => $bps,
        ];
    }

    private function payoutAmountsInUsd(string $payout, string $receivingPerUsd, int $bps): array
    {
        $principal = bcadd(bcdiv($payout, $receivingPerUsd, 3), '0.005', 2);
        $fee = bcadd(bcdiv(bcmul($principal, (string) $bps, 2), '10000', 6), '0.005', 2);

        return ['amount' => $principal, 'handling_fee' => $fee, 'total_funds' => bcadd($principal, $fee, 2), 'supplier_amount' => $principal];
    }

    public function calculateSendBill(string $amount, string $rate, int $bps): array
    {
        return $this->calculate($amount, $bps) + ['supplier_amount' => $this->convert($amount, $rate)];
    }

    public function baseRates(?object $settings): array
    {
        return json_decode($settings->fx_rates ?? '{}', true, 512, JSON_THROW_ON_ERROR);
    }

    public function savedAmountInUsd(string $amount, string $currency, array $sources): ?string
    {
        if ($currency === 'USD') return bcadd($amount, '0', 2);

        $perUsd = (string) ($sources['USD/'.$currency] ?? '');
        if (preg_match('/^\d+(\.\d+)?$/D', $perUsd) && bccomp($perUsd, '0', 12) > 0) {
            return bcadd(bcdiv($amount, $perUsd, 3), '0.005', 2);
        }

        $usdPerUnit = (string) ($sources[$currency.'/USD'] ?? '');
        if (preg_match('/^\d+(\.\d+)?$/D', $usdPerUnit) && bccomp($usdPerUnit, '0', 12) > 0) {
            return bcadd(bcmul($amount, $usdPerUnit, 3), '0.005', 2);
        }

        return null;
    }

    public function receiptAmountsInUsd(object $record): array
    {
        $snapshot = json_decode($record->fx_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $sources = $snapshot['sources'] ?? [];
        if (($snapshot['rounding'] ?? null) === 'usd_first') {
            $receivingPerUsd = $record->supplier_currency === 'USD' ? '1' : ($sources['USD/'.$record->supplier_currency] ?? null);
            if ($receivingPerUsd !== null) {
                return $this->payoutAmountsInUsd((string) $record->supplier_amount, $receivingPerUsd, (int) $record->fee_bps);
            }
        }
        $amounts = [];
        foreach (['amount', 'total_funds', 'supplier_amount'] as $field) {
            $currency = $field === 'supplier_amount' ? $record->supplier_currency : $record->currency;
            $amounts[$field] = $this->savedAmountInUsd((string) $record->$field, $currency, $sources);
        }
        $amounts['handling_fee'] = $amounts['total_funds'] !== null && $amounts['amount'] !== null
            ? bcsub($amounts['total_funds'], $amounts['amount'], 2)
            : null;

        return $amounts;
    }

    public function exchangeCurrencies()
    {
        return DB::table('currencies')->where('status', 1)->where('code', '<>', 'USD')
            ->whereRaw('LENGTH(code) = 3')->orderBy('code')->pluck('code');
    }

    public function rates(?object $settings = null): array
    {
        $currencies=DB::table('currencies')->where('status',1)->orderBy('code')->pluck('code'); $rates=[];
        $stored = $this->baseRates($settings ?? DB::table('fcp_settings')->find(1));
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
