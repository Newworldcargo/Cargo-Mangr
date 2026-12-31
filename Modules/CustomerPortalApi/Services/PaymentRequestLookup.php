<?php

namespace Modules\CustomerPortalApi\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;

/** A request UUID remains bound to its original intent, including deduplicated requests. */
class PaymentRequestLookup
{
    public function find(int $clientId, string $key, ?string $fingerprint = null): ?PortalPaymentIntent
    {
        $intent = PortalPaymentIntent::where('client_id', $clientId)->where('request_key', $key)->first();
        $recorded = $intent?->request_fingerprint;
        if (!$intent) {
            $alias = DB::table('customer_portal_payment_request_aliases')
                ->where('client_id', $clientId)->where('request_key', $key)->first();
            if (!$alias) return null;
            $intent = PortalPaymentIntent::whereKey($alias->payment_intent_id)
                ->where('client_id', $clientId)->where('invoice_id', $alias->invoice_id)->first();
            // A broken mapping must not release a payment request for reuse.
            if (!$intent) throw ValidationException::withMessages(['idempotencyKey' => 'This payment request requires reconciliation.']);
            $recorded = $alias->request_fingerprint;
        }
        if ($fingerprint !== null && !hash_equals((string) $recorded, $fingerprint)) {
            throw ValidationException::withMessages(['idempotencyKey' => 'This payment request was already used with different details.']);
        }
        return $intent;
    }

    // Called under the same client + shipment + invoice row locks as creation.
    public function bindExisting(int $clientId, string $key, string $fingerprint, PortalPaymentIntent $intent): void
    {
        DB::table('customer_portal_payment_request_aliases')->insert([
            'client_id' => $clientId, 'invoice_id' => $intent->invoice_id,
            'request_key' => $key, 'request_fingerprint' => $fingerprint,
            'payment_intent_id' => $intent->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
