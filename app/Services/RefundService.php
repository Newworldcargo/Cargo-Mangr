<?php

namespace App\Services;

use App\Models\{RefundRequest, Transxn};
use Modules\Cargo\Entities\Shipment;
use RuntimeException;
use Illuminate\Support\Facades\{DB, Schema};

class RefundService
{
    public function applyRefund(Shipment $shipment, float $amount, string $type, ?string $reason = null, ?int $requestId = null): array
    {
        // The shipment lock is shared with offer/dispatch and online settlement.
        // Re-read the bill under it; the caller may have loaded an old paid snapshot.
        return DB::transaction(function () use ($shipment, $amount, $type, $reason, $requestId) {
            $current = Shipment::lockForUpdate()->findOrFail($shipment->id);
            if (Schema::hasTable('mobile_assignments') && DB::table('mobile_assignments')
                ->where('active_shipment', $current->id)->lockForUpdate()->first()) {
                throw new RuntimeException('An active mobile delivery must be resolved by Dispatch before refunding.');
            }
            if ($current->booking_source === 'online_booking'
                && \Modules\Cargo\Services\Mobile\RiderFare::find($current->id)?->reported_at) {
                throw new RuntimeException('Reconcile the direct payment with the collecting rider before recording a refund.');
            }
            if (!$current->paid) {
                throw new RuntimeException('Shipment is not eligible for refund.');
            }
            $pending = RefundRequest::where('shipment_id', $current->id)
                ->where('status', RefundRequest::STATUS_PENDING)->lockForUpdate()->first();
            if ($requestId !== null ? (!$pending || (int) $pending->id !== $requestId) : (bool) $pending) {
                throw new RuntimeException('Review the pending refund request before refunding.');
            }
            return $this->applyLockedRefund($current, $amount, $type, $reason, $pending?->transxn_id);
        }, 3);
    }

    private function applyLockedRefund(Shipment $shipment, float $amount, string $type, ?string $reason, ?int $expectedBill): array
    {
        $transaction = Transxn::where('shipment_id', $shipment->id)
            ->where('status', '!=', Transxn::STATUS_VOIDED_DUPLICATE)->latest('id')->lockForUpdate()->first();
        if (!$transaction instanceof Transxn || ($expectedBill !== null && (int) $transaction->id !== $expectedBill)) {
            throw new RuntimeException('Transaction not found for this shipment.');
        }

        $total = (float) $transaction->total;
        $alreadyRefunded = (float) ($transaction->refunded_amount ?? 0);
        $remaining = max($total - $alreadyRefunded, 0.0);

        if ($remaining <= 0) {
            throw new RuntimeException('This transaction has already been fully refunded.');
        }

        if ($type === 'full') {
            $refundAmount = $remaining;
        } elseif ($type === 'partial') {
            $refundAmount = $amount;
        } else {
            throw new RuntimeException('Invalid refund type.');
        }

        if ($refundAmount <= 0) {
            throw new RuntimeException('Refund amount must be greater than zero.');
        }

        if ($refundAmount - $remaining > 0.01) {
            throw new RuntimeException('Refund amount exceeds the remaining balance.');
        }

        $newRefundedAmount = round($alreadyRefunded + $refundAmount, 2);
        $isFullyRefunded = $newRefundedAmount >= ($total - 0.01);
        if ($isFullyRefunded) {
            $newRefundedAmount = $total;
        }

        if ($isFullyRefunded) {
            $paymentReceipts = $shipment->paymentReceipts;
            if ($paymentReceipts->count() > 0) {
                $tableHasRefundedColumns = \Illuminate\Support\Facades\Schema::hasColumn('shipment_payment_receipts', 'refunded');
                if ($tableHasRefundedColumns) {
                    foreach ($paymentReceipts as $paymentReceipt) {
                        $paymentReceipt->update([
                            'refunded' => true,
                            'refunded_at' => now(),
                            'refund_reason' => $reason ?? 'Manual refund',
                        ]);
                    }
                } else {
                    foreach ($paymentReceipts as $paymentReceipt) {
                        $paymentReceipt->delete();
                    }
                }
            }
        }

        $transaction->update([
            'status' => $isFullyRefunded ? 'refunded' : 'partially_refunded',
            'refunded_at' => now(),
            'refund_reason' => $reason ?? 'Manual refund',
            'refunded_amount' => $newRefundedAmount,
        ]);

        if ($isFullyRefunded) {
            $shipment->paid = 0;
            $shipment->save();
        }

        return [
            'transaction_id' => $transaction->id,
            'refund_amount' => $refundAmount,
            'refunded_total' => $newRefundedAmount,
            'status' => $transaction->status,
        ];
    }
}
