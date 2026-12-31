<?php

namespace App\Services;

use App\Models\Transxn;
use Modules\Cargo\Entities\Shipment;
use Modules\CustomerPortalApi\Services\PaymentAttemptGuard;

class WarehouseFreightPayment
{
    public function proof(Shipment $shipment): array
    {
        $invoice = $shipment->receipt;
        $total = $invoice ? PaymentAttemptGuard::minorUnits($invoice->total) : null;
        $currency = $invoice ? strtoupper((string) $invoice->currency) : null;
        $allLines = $shipment->paymentReceipts->filter(fn ($line) => $invoice?->receipt_number
            && ($line->receipt_number === $invoice->receipt_number || str_starts_with($line->receipt_number, $invoice->receipt_number . '-')));
        $validLines = $allLines->filter(fn ($line) => ! $line->refunded && in_array($line->status ?? 'active', ['active', 'completed'], true)
            && strtoupper((string) $line->currency) === $currency);
        $received = $validLines->sum(fn ($line) => PaymentAttemptGuard::minorUnits($line->amount) ?? 0);

        $paymentStatus = match (true) {
            $invoice && in_array($invoice->status, [Transxn::STATUS_REFUNDED, Transxn::STATUS_PARTIALLY_REFUNDED, Transxn::STATUS_REFUND_REQUESTED], true) => 'refund_review',
            $invoice?->status === Transxn::STATUS_PARTIALLY_PAID => 'partial',
            ! $shipment->paid => 'unpaid',
            ! $invoice || $invoice->status !== Transxn::STATUS_COMPLETED || ! $invoice->receipt_number
                || ! preg_match('/^[A-Z]{3}$/', $currency ?? '') || $total === null => 'unverified',
            $allLines->isNotEmpty() && ($received !== $total || $validLines->count() !== $allLines->count()) => 'unverified',
            default => 'paid',
        };

        $status = $shipment->contact_pending ? 'contact_pending' : $paymentStatus;
        $completion = $paymentStatus === 'paid' ? ($validLines->max('created_at') ?: $invoice->updated_at) : null;

        return [
            'shipment_id' => $shipment->id,
            'tracking' => $shipment->code,
            'consignment_id' => $shipment->consignment_id,
            'client_id' => $shipment->client_id,
            'status' => $status,
            'receipt' => $status === 'paid' ? $invoice->receipt_number : null,
            'currency' => $currency,
            'total_minor' => $total,
            'freight_settled' => $paymentStatus === 'paid',
            'settlement_receipt' => $paymentStatus === 'paid' ? $invoice->receipt_number : null,
            'paid_on' => $completion ? \Illuminate\Support\Carbon::parse($completion)->toDateString() : null,
            'paid_at' => $completion ? \Illuminate\Support\Carbon::parse($completion)->utc()->toIso8601String() : null,
        ];
    }
}
