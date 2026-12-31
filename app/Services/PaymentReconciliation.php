<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\MobileMoney;

final class PaymentReconciliation
{
    public const CHANNELS = [
        'online' => 'Online',
        'offline' => 'Offline',
        'mixed' => 'Mixed channels',
        'unverified' => 'Channel unverified',
        'none' => 'No recorded channel',
    ];

    public const CHECKS = [
        'follow_up' => 'Failed and still unpaid',
        'outstanding' => 'Outstanding invoices',
        'missing_receipt' => 'Completed without receipt',
        'review' => 'Lipila review',
        'pending' => 'Lipila pending',
        'failed' => 'Any failed attempt',
        'succeeded' => 'Lipila confirmed',
        'refund' => 'Refunds and requests',
        'duplicate' => 'Voided duplicates',
    ];

    // Receipts are shipment-scoped. Match the invoice number (including split
    // suffixes) for manual entries and the unique receipt link for Lipila.
    // The scalar aggregate keeps split payments from multiplying bill totals.
    private const CHANNEL = <<<'SQL'
        CASE
        WHEN transxns.status IN ('pending','unpaid','voided_duplicate') THEN 'none'
        ELSE (
            SELECT CASE
                WHEN COUNT(*) = 0 THEN 'unverified'
                WHEN SUM(CASE
                    WHEN p.id IS NOT NULL AND p.provider = 'lipila' AND p.status = 'succeeded'
                        AND p.invoice_id = transxns.id AND p.shipment_id = r.shipment_id
                        AND p.client_id = s.client_id AND p.currency = r.currency
                        AND p.amount_minor = ROUND(r.amount * 100) THEN 0
                    WHEN p.id IS NULL AND r.method_of_payment IN
                        ('airtel','mtn','zamtel','cash_payment','bank_transfer','invoice_payment','card_payment','other')
                        AND transxns.receipt_number <> '' AND (
                            r.receipt_number = transxns.receipt_number OR (
                                SUBSTR(r.receipt_number,1,LENGTH(transxns.receipt_number)) = transxns.receipt_number
                                AND SUBSTR(r.receipt_number,LENGTH(transxns.receipt_number)+1,1) = '-'
                            )
                        ) THEN 0
                    ELSE 1 END) > 0 THEN 'unverified'
                WHEN COUNT(p.id) = 0 THEN 'offline'
                WHEN COUNT(p.id) = COUNT(*) THEN 'online'
                ELSE 'mixed' END
            FROM shipment_payment_receipts r
            JOIN shipments s ON s.id = r.shipment_id
            LEFT JOIN customer_portal_payment_intents p ON p.receipt_id = r.id
            WHERE r.shipment_id = transxns.shipment_id AND r.status IN ('active','completed')
            AND r.refunded = CASE WHEN transxns.status = 'refunded' THEN 1 ELSE 0 END
        ) END
        SQL;

    public static function channel(Request $request): ?string
    {
        return $request->validate([
            'payment_channel' => ['nullable', 'string', Rule::in(array_keys(self::CHANNELS))],
        ])['payment_channel'] ?? null;
    }

    public static function check(Request $request): ?string
    {
        return $request->validate([
            'reconciliation' => ['nullable', 'string', Rule::in(array_keys(self::CHECKS))],
        ])['reconciliation'] ?? null;
    }

    public static function withChannel(Builder $query): Builder
    {
        return $query->selectRaw(self::CHANNEL.' AS payment_channel');
    }

    public static function filter(Builder $query, ?string $channel, ?string $check = null): Builder
    {
        if ($channel) $query->whereRaw(self::CHANNEL.' = ?', [$channel]);
        if (!$check) return $query;
        if ($check === 'missing_receipt') {
            return $query->where('status', 'completed')->where('total', '>', 0)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipment_payment_receipts as r')
                    ->whereColumn('r.shipment_id', 'transxns.shipment_id')->where('r.refunded', false)
                    ->whereIn('r.status', ['active','completed'])->where('r.amount', '>', 0));
        }
        if ($check === 'refund') return $query->whereIn('status', ['refund_requested','partially_refunded','refunded']);
        if ($check === 'duplicate') return $query->where('status', 'voided_duplicate');

        if (in_array($check, ['outstanding', 'follow_up'], true)) {
            $query->whereIn('status', ['pending','unpaid','partially_paid'])->where('total', '>', 0)
                ->whereHas('shipment', fn ($s) => $s->where('paid', false))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('transxns as newer')
                    ->whereColumn('newer.shipment_id', 'transxns.shipment_id')
                    ->whereColumn('newer.id', '>', 'transxns.id')->where('newer.status', '<>', 'voided_duplicate'));
            if ($check === 'outstanding') return $query;

            // Historical failures on paid, replaced or still processing bills
            // are visible in history but must never become retry instructions.
            $query->whereIn('status', ['pending','unpaid'])
                ->whereDoesntHave('shipment.paymentReceipts', fn ($r) => $r->where('refunded', false))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('customer_portal_payment_intents as other')
                    ->where(fn ($links) => $links->whereColumn('other.shipment_id', 'transxns.shipment_id')
                        ->orWhereIn('other.invoice_id', fn ($bills) => $bills->select('id')->from('transxns as linked')
                            ->whereColumn('linked.shipment_id', 'transxns.shipment_id')))
                    ->where('other.status', '<>', 'failed'));
            $check = 'failed';
        }

        return $query->whereExists(fn ($q) => $q->selectRaw('1')->from('customer_portal_payment_intents as i')
            ->join('shipments as owner', 'owner.id', '=', 'i.shipment_id')
            ->whereColumn('owner.client_id', 'i.client_id')->whereColumn('i.shipment_id', 'transxns.shipment_id')
            ->whereColumn('i.invoice_id', 'transxns.id')->where('i.provider', 'lipila')
            ->whereIn('i.status', $check === 'pending' ? ['processing','requires_action'] : [$check]));
    }

    // Only fetch attempts for already authorized rows. Never expose checkout
    // URLs, billing snapshots, payer numbers or customer session tokens.
    public static function history(Collection $bills): Collection
    {
        if ($bills->isEmpty()) return collect();
        return PortalPaymentIntent::from('customer_portal_payment_intents as i')
            ->join('transxns as t', 't.id', '=', 'i.invoice_id')
            ->join('shipments as s', 's.id', '=', 'i.shipment_id')
            ->whereColumn('t.shipment_id', 'i.shipment_id')->whereColumn('s.client_id', 'i.client_id')
            ->whereIn('i.invoice_id', $bills->pluck('id'))->whereIn('i.shipment_id', $bills->pluck('shipment_id'))
            ->where('i.provider', 'lipila')->orderByDesc('i.id')
            ->get(['i.invoice_id','i.status','i.method','i.provider','i.billing_snapshot','i.intent_id',
                'i.amount_minor','i.currency','i.created_at','i.last_checked_at','i.superseded_by','i.cash_override_at'])
            ->groupBy('invoice_id')->map(fn ($items) => $items->map(function ($item) {
                $network = MobileMoney::details($item)['confirmedNetwork'] ?? null;

                return [
                    'reference' => $item->intent_id,
                    'status' => match ($item->status) {
                        'succeeded' => 'Confirmed', 'failed' => 'Failed', 'review' => 'Needs review',
                        'processing','requires_action' => 'Pending', default => 'Unknown',
                    },
                    'method' => $item->method === 'card' ? 'Card' : (MobileMoney::NETWORKS[$network] ?? 'Mobile money'),
                    'amount' => $item->currency.' '.number_format($item->amount_minor / 100, 2),
                    'created' => $item->created_at, 'checked' => $item->last_checked_at,
                    'superseded' => (bool) $item->superseded_by, 'cash_override' => (bool) $item->cash_override_at,
                ];
            }));
    }
}
