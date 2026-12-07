<?php

namespace Modules\Fcp\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class FcpFunding
{
    public function __construct(private FcpLedger $ledger) {}

    public function quote(object $request): ?array
    {
        if ($request->deposit_quote) {
            return json_decode($request->deposit_quote, true, 512, JSON_THROW_ON_ERROR);
        }

        $branchId = (int) ($request->branch_id ?: config('fcp.unassigned_branch_id'));
        if (!DB::table('branches')->where('id', $branchId)->where('is_archived', 0)->exists()) {
            return null;
        }
        try {
            $settings = DB::table('fcp_settings')->find(1);
            $fx = $this->ledger->exchange($request->currency, $request->supplier_currency, $this->ledger->baseRates($settings));
            $amounts = $this->ledger->calculateSendBill((string) $request->amount, $fx['exchange_rate'], (int) $settings->fee_bps);
            $payout = $amounts['supplier_amount'];
            unset($amounts['supplier_amount']);
            return $amounts + $fx + [
                'branch_id' => $branchId,
                'currency' => $request->currency,
                'supplier_currency' => $request->supplier_currency,
                'supplier_amount' => $payout,
            ];
        } catch (ValidationException) {
            return null;
        }
    }

    public function token(object $request, array $quote): string
    {
        return hash('sha256', json_encode([$request->id, $request->payment_method, $quote], JSON_THROW_ON_ERROR));
    }

    public function display(object $request, ?array $quote): ?array
    {
        if (!$quote) return null;

        return [
            'token' => $this->token($request, $quote),
            'currency' => $quote['currency'],
            'amount' => $quote['amount'],
            'handlingFee' => $quote['handling_fee'],
            'total' => $quote['total_funds'],
            'receivingCurrency' => $quote['supplier_currency'],
            'receivingAmount' => $quote['supplier_amount'],
        ];
    }

    // Called within the transaction holding the request row lock.
    public function fixDepositQuote(object $request): void
    {
        if (!$request->deposit_quote && ($quote = $this->quote($request))) {
            $request->deposit_quote = json_encode($quote, JSON_THROW_ON_ERROR);
            DB::table('fcp_customer_requests')->where('id', $request->id)->update(['deposit_quote' => $request->deposit_quote]);
        }
    }

    // The request row lock serializes staff approval and payment confirmation.
    public function record(object $request, array $quote, int $actorId, string $reference): int
    {
        if ($request->funded_transaction_id) return (int) $request->funded_transaction_id;

        $client = DB::table('clients')->where('id', $request->client_id)->first(['name', 'user_id']);
        if (!$client) throw new \RuntimeException('The customer profile needs reconciliation.');

        $id = $this->ledger->insertTransaction($quote + [
            'request_key' => (string) Str::uuid(),
            'customer_request_id' => $request->id,
            'client_id' => $request->client_id,
            'client_name' => $client->name,
            'supplier_name' => $request->supplier_name,
            'supplier_phone' => $request->supplier_phone,
            'supplier_email' => $request->supplier_email,
            'invoice_reference' => $request->invoice_reference,
            'route' => $request->route,
            'notes' => $request->notes,
            'funding_method' => $request->payment_method,
            'funding_reference' => $reference,
            'funding_proof_hash' => $request->deposit_proof_hash,
            'funded_at' => now(),
            'status' => 'pending',
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('fcp_customer_requests')->where('id', $request->id)->update([
            'funded_transaction_id' => $id, 'branch_id' => $quote['branch_id'], 'updated_at' => now(),
        ]);
        $this->ledger->event((object) ['id' => $actorId], $id, 'customer_funds_confirmed', [
            'request' => 'FCP-R-'.$request->id,
            'method' => $request->payment_method,
            'reference' => $reference,
            'amount' => $quote['total_funds'],
            'currency' => $quote['currency'],
        ]);
        return $id;
    }
}
