<?php

namespace Modules\CustomerPortalApi\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;

final class MobileMoney
{
    public const NETWORKS = ['airtel' => 'Airtel', 'mtn' => 'MTN', 'zamtel' => 'Zamtel'];

    public static function details(PortalPaymentIntent $intent): array
    {
        if ($intent->provider !== 'lipila' || $intent->method !== 'mobile-money') return [];

        $selected = $intent->billing_snapshot['network'] ?? null;
        $actual = $intent->status === 'succeeded' ? ($intent->billing_snapshot['confirmed_network'] ?? null) : null;
        $label = is_string($actual) ? (self::NETWORKS[$actual] ?? null) : null;
        return [
            'paymentChannel' => 'online',
            'paymentMethodLabel' => $label ? 'Mobile money · '.$label : 'Mobile money',
            'selectedNetwork' => is_string($selected) && isset(self::NETWORKS[$selected]) ? $selected : null,
            'confirmedNetwork' => $label ? $actual : null,
        ];
    }

    // Only call with authenticated provider status or the signed JSON body.
    public static function reportedNetwork(PortalPaymentIntent $intent, array $data): ?string
    {
        if ($intent->method !== 'mobile-money' || $intent->provider !== 'lipila'
            || ($data['referenceId'] ?? null) !== $intent->intent_id
            || ($data['status'] ?? null) !== 'Successful' || ($data['type'] ?? null) !== 'Collection'
            || ($data['currency'] ?? null) !== $intent->currency
            || PaymentAttemptGuard::minorUnits($data['amount'] ?? null) !== $intent->amount_minor
            || !is_string($data['paymentType'] ?? null)) return null;

        return match (strtolower(trim($data['paymentType']))) {
            'airtelmoney', 'airtel' => 'airtel',
            'mtnmoney', 'mtn' => 'mtn',
            'zamtelkwacha', 'zamtel kwacha', 'zamtelmoney', 'zamtel' => 'zamtel',
            default => null,
        };
    }

    // A signed notification can arrive after status polling has already settled the invoice.
    public static function recordNotification(PortalPaymentIntent $intent, array $data): void
    {
        $network = self::reportedNetwork($intent, $data);
        if (!$network || $intent->status !== 'succeeded' || isset($intent->billing_snapshot['confirmed_network'])) return;
        DB::transaction(function () use ($intent, $network) {
            $locked = PortalPaymentIntent::whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'succeeded' || !$locked->receipt_id || isset($locked->billing_snapshot['confirmed_network'])) return;
            $locked->update(['billing_snapshot' => array_merge($locked->billing_snapshot ?? [], ['confirmed_network' => $network]),
                'revision' => $locked->revision + 1]);
        });
    }

    // The parent receipt stores only the first method of a split payment.
    // Use the successful intent's exact receipt link for online details.
    public static function forInvoices(Collection $invoices): Collection
    {
        $paid = $invoices->filter(fn ($invoice) => $invoice->isCompleted())->keyBy('id');
        if ($paid->isEmpty()) return collect();
        return PortalPaymentIntent::from('customer_portal_payment_intents as p')
            ->join('shipment_payment_receipts as r', 'r.id', '=', 'p.receipt_id')
            ->whereIn('p.client_id', $paid->pluck('shipment.client_id')->filter()->unique()->values())
            ->whereIn('p.shipment_id', $paid->pluck('shipment_id')->unique()->values())
            ->whereIn('p.invoice_id', $paid->keys())->whereColumn('p.shipment_id', 'r.shipment_id')
            ->where('p.provider', 'lipila')->where('p.method', 'mobile-money')->where('p.status', 'succeeded')
            ->whereIn('r.status', ['active', 'completed'])->where('r.refunded', false)
            ->get(['p.invoice_id', 'p.shipment_id', 'p.client_id', 'p.status', 'p.method', 'p.provider', 'p.billing_snapshot'])
            ->filter(function ($intent) use ($paid) {
                $invoice = $paid->get($intent->invoice_id);
                return $invoice && $invoice->shipment_id == $intent->shipment_id
                    && $invoice->shipment?->client_id == $intent->client_id;
            })->mapWithKeys(fn ($intent) => [$intent->invoice_id => self::details($intent)]);
    }
}
