<?php

namespace Modules\Reports\Services;

use App\Models\Transxn;
use App\Services\PaymentReconciliation;
use App\Services\ShipmentServiceGroup;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Company-wide recorded activity. All calculations use integer minor units. */
final class FinancialOverview
{
    public function __construct(private ShipmentServiceGroup $groups) {}

    public function report(Carbon $start, Carbon $end): array
    {
        $from = $start->copy()->startOfDay();
        $until = $end->copy()->startOfDay()->addDay();

        return DB::transaction(function () use ($from, $until) {
            $currencies = ['ZMW' => $this->emptyCurrency()];
            $legacy = 0;
            $fallback = 0;
            foreach ($this->payments($from, $until) as $row) {
                $unit = $row->unit;
                $currencies[$unit] ??= $this->emptyCurrency();
                foreach (['gross','refunds','net'] as $field) {
                    $amount = (int) $row->$field;
                    $currencies[$unit]['services'][$row->service][$field] += $amount;
                    $currencies[$unit][$field] += $amount;
                }
                $legacy += (int) $row->legacy;
                $fallback += (int) $row->fallback;
            }

            $missingReceipts = PaymentReconciliation::filter(Transxn::query(), null, 'missing_receipt')
                ->where('created_at', '>=', $from)->where('created_at', '<', $until)->count();
            $operators = $this->operators($from, $until);
            $fees = array_sum(array_column($operators, 'netFees'));
            $commissions = array_sum(array_column($operators, 'netCommission'));
            // A direct payment is part of customer gross, but the rider retained it.
            // NWC's share already appears in the posted float debits.
            $riderCollections = app()->environment('staging') ? (int) DB::table('local_rider_fares')
                ->whereNotNull('reported_at')->where('settled_at','>=',$from)->where('settled_at','<',$until)
                ->sum('amount_minor') : 0;
            $contribution = $currencies['ZMW']['net'] + $fees - $commissions - $riderCollections;

            return compact('currencies','operators','fees','commissions','contribution','riderCollections','legacy','fallback','missingReceipts');
        });
    }

    private function emptyCurrency(): array
    {
        $empty = ['gross'=>0, 'refunds'=>0, 'net'=>0];
        return $empty + ['services' => array_fill_keys(array_keys(ShipmentServiceGroup::LABELS), $empty)];
    }

    private function payments(Carbon $from, Carbon $until)
    {
        // A bill can be opened before settlement and have several payment lines.
        // Count each recorded receipt once, including payments later refunded.
        $receipts = DB::table('shipment_payment_receipts')
            ->whereIn('status', ['active','completed'])->where('amount', '>', 0)
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->selectRaw($this->groups->receiptExpression()." AS service, currency, ROUND(amount * 100) AS gross,
                0 AS refunds, 0 AS fallback");

        // Direct and reviewed refunds both produce an approved record per event.
        // The invoice's refunded_amount is cumulative and must not be added again.
        $approved = DB::table('transxns')->join('refund_requests as r', function ($join) {
            $join->on('r.transxn_id', '=', 'transxns.id')->on('r.shipment_id', '=', 'transxns.shipment_id');
        })->where('transxns.status', '<>', 'voided_duplicate')
            ->where('r.status', 'approved')->where('r.amount', '>', 0)
            ->where('r.refunded_at', '>=', $from)->where('r.refunded_at', '<', $until)
            ->selectRaw($this->groups->transactionExpression().', transxns.currency, 0, ROUND(r.amount * 100), 0');

        $legacy = DB::table('transxns')->where('status', '<>', 'voided_duplicate')
            ->where('refunded_at', '>=', $from)->where('refunded_at', '<', $until)
            ->where(fn (Builder $q) => $q->where('status', 'refunded')->orWhere('refunded_amount', '>', 0))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('refund_requests as r')
                ->whereColumn('r.transxn_id', 'transxns.id')->whereColumn('r.shipment_id', 'transxns.shipment_id')
                ->where('r.status', 'approved')->whereNotNull('r.refunded_at')->where('r.amount', '>', 0))
            ->selectRaw($this->groups->transactionExpression().', currency, 0,
                ROUND((CASE WHEN refunded_amount > 0 THEN refunded_amount ELSE total END) * 100), 1');

        $unit = "COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'ZMW')";
        return DB::query()->fromSub($receipts->unionAll($approved)->unionAll($legacy), 'events')
            ->selectRaw("service, $unit AS unit, SUM(gross) AS gross, SUM(refunds) AS refunds,
                SUM(gross - refunds) AS net, SUM(fallback) AS fallback,
                SUM(CASE WHEN currency IS NULL OR TRIM(currency) = '' THEN 1 ELSE 0 END) AS legacy")
            ->groupBy('service')->groupByRaw($unit)->orderBy('unit')->get();
    }

    private function operators(Carbon $from, Carbon $until): array
    {
        $empty = array_fill_keys(['purchase','delivery','daily','fee_reversal','commission_pending','commission_reversal'], 0);
        $roles = ['agent' => $empty, 'driver' => $empty];
        $entries = DB::table('operator_entries')->whereIn('role', array_keys($roles))
            ->whereIn('kind', array_keys($empty))->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->selectRaw('role, kind, SUM(amount_minor) AS amount')->groupBy('role','kind')->get();
        foreach ($entries as $entry) {
            $roles[$entry->role][$entry->kind] = (int) $entry->amount;
        }
        foreach ($roles as $role => $values) {
            // Fees are debits from the operator perspective. Purchases fund
            // balances and never count as a second source of earnings.
            $roles[$role]['netFees'] = -($values['delivery'] + $values['daily'] + $values['fee_reversal']);
            $roles[$role]['netCommission'] = $values['commission_pending'] + $values['commission_reversal'];
        }
        return $roles;
    }
}
