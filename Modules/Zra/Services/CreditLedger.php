<?php

namespace Modules\Zra\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Applies accepted fiscal credits to receivables. Never records or initiates a refund. */
final class CreditLedger
{
    /** Must be called after persisting acceptance, inside the same default-connection transaction. */
    public function applyAccepted(object $document): void
    {
        $db = DB::connection();
        if ($db->transactionLevel() < 1) {
            throw new DomainException('Fiscal credit posting requires the acceptance transaction.');
        }
        // A savepoint keeps posting atomic even if a caller catches a posting error.
        $db->transaction(function () use ($db, $document) {
            $credit = $db->table('zra_documents')->where('id', $document->id)->first();
            if (!$credit || $credit->kind !== 'credit_note' || $credit->state !== 'accepted') {
                throw new DomainException('Only an accepted fiscal credit note can be posted.');
            }
            if (($credit->environment ?? null) === 'sandbox') return;
            if (($credit->environment ?? null) !== 'production') {
                throw new DomainException('Only production fiscal credits can change invoice balances.');
            }
            // Invoice locking serializes allocations with payments and other credits.
            $invoice = $db->table('billing_invoices')->where('id', $credit->invoice_id)->lockForUpdate()->first();
            $credit = $db->table('zra_documents')->where('id', $credit->id)->lockForUpdate()->first();
            if (!$invoice || !$invoice->issued_at || !in_array($invoice->status, ['issued', 'partially_paid', 'paid'], true)
                || $credit->kind !== 'credit_note' || $credit->state !== 'accepted' || $credit->environment !== 'production'
                || (int) $credit->invoice_id !== (int) $invoice->id) {
                throw new DomainException('The fiscal credit must belong to an issued invoice.');
            }
            $original = $db->table('zra_documents')->where('id', $credit->original_id)->first();
            if (!$original || $original->kind !== 'invoice' || $original->state !== 'accepted'
                || ($original->environment ?? null) !== 'production'
                || (int) $original->invoice_id !== (int) $invoice->id
                || (int) $credit->branch_id !== (int) $invoice->branch_id
                || (int) $original->branch_id !== (int) $invoice->branch_id
                || $credit->currency !== $invoice->currency || $original->currency !== $invoice->currency) {
                throw new DomainException('The credit and original fiscal invoice must match the billing invoice.');
            }
            $amount = (int) $credit->total_minor;
            $tax = (int) $credit->tax_minor;
            $existing = $db->table('billing_fiscal_credits')->where('document_id', $credit->id)->lockForUpdate()->first();
            if ($existing) {
                if ((int) $existing->invoice_id !== (int) $invoice->id || (int) $existing->amount_minor !== $amount
                    || (int) $existing->tax_minor !== $tax || $existing->currency !== $credit->currency) {
                    throw new DomainException('The fiscal credit differs from its existing allocation.');
                }
                return;
            }
            // Current reads are necessary under MySQL REPEATABLE READ: the outer
            // acceptance transaction may have established an older snapshot.
            $allocations = $db->table('billing_fiscal_credits')->where('invoice_id', $invoice->id)->lockForUpdate()->get();
            $credited = (int) $allocations->sum('amount_minor');
            $creditedTax = (int) $allocations->sum('tax_minor');
            if ($amount <= 0 || $tax < 0 || $tax > $amount || (int) $credit->created_by < 1
                || $amount > min((int) $invoice->total_minor, (int) $original->total_minor) - $credited
                || $tax > min((int) $invoice->tax_minor, (int) $original->tax_minor) - $creditedTax) {
                throw new DomainException('The fiscal credit exceeds the remaining original invoice value or tax.');
            }
            $db->table('billing_fiscal_credits')->insert([
                'document_id'=>$credit->id, 'invoice_id'=>$invoice->id, 'amount_minor'=>$amount,
                'tax_minor'=>$tax, 'currency'=>$credit->currency, 'created_by'=>$credit->created_by, 'created_at'=>now(),
            ]);
            $remaining = (int) $invoice->total_minor - (int) $invoice->paid_minor - $credited - $amount;
            $db->table('billing_invoices')->where('id', $invoice->id)->update([
                'status'=>$remaining <= 0 ? 'paid' : ((int) $invoice->paid_minor > 0 ? 'partially_paid' : 'issued'),
                'updated_at'=>now(),
            ]);
            $db->table('billing_events')->insert([
                'invoice_id'=>$invoice->id, 'actor_id'=>$credit->created_by, 'event'=>'fiscal_credit_applied',
                'details'=>json_encode(['document_id'=>(int) $credit->id, 'amount_minor'=>$amount,
                    'currency'=>$credit->currency, 'balance_minor'=>max(0, $remaining),
                    'credit_balance_minor'=>max(0, -$remaining)], JSON_THROW_ON_ERROR),
                'created_at'=>now(),
            ]);
        });
    }
}
