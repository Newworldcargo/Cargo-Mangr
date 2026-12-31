<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Modules\CustomerPortalApi\Services\MobileMoney;
use Illuminate\Http\Request;
use Modules\Cargo\Services\Mobile\OperatorPurchaseVerifier;
use Modules\CustomerPortalApi\Services\StagingCollection;
use Illuminate\Routing\Controller;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\LipilaGateway;
use Modules\CustomerPortalApi\Services\LipilaPayments;
use Modules\Fcp\Services\FcpOnlinePayments;

class LipilaWebhookController extends Controller
{
    public function __invoke(Request $request, LipilaGateway $gateway, LipilaPayments $payments, FcpOnlinePayments $supplierPayments)
    {
        $reference = $request->input('referenceId', $request->input('data.referenceId'));
        $operator = false;
        if (StagingCollection::active()) {
            abort_unless(is_string($reference), 401);
            $gateway = StagingCollection::forReference($reference, 'customer');
            if (!$gateway) {
                $operator = true;
                $gateway = StagingCollection::forReference($reference, 'agent')
                    ?? StagingCollection::forReference($reference, 'driver');
                abort_unless($gateway, 401);
            } else {
                $payments = new LipilaPayments($gateway);
            }
        }
        abort_unless($gateway->verifyWebhook($request), 401);
        if (!is_string($reference)) return response()->json(['received' => false], 422);
        $intent = $operator ? null : PortalPaymentIntent::where('provider', 'lipila')->where('intent_id', $reference)->first();
        if ($gateway instanceof StagingCollection) abort_unless($operator || $intent, 401);
        $supplierAttempt = ($operator || $intent) ? null : \Illuminate\Support\Facades\DB::table('fcp_payment_attempts')->where('reference', $reference)->first();
        if ($operator || $intent || $supplierAttempt) {
            $eventHash = hash('sha256', (string) $request->header('webhook-id'));
            $payloadHash = hash('sha256', $request->getContent());
            \Illuminate\Support\Facades\DB::table('payment_webhook_events')->insertOrIgnore([
                'provider' => 'lipila', 'event_hash' => $eventHash, 'payload_hash' => $payloadHash,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $event = \Illuminate\Support\Facades\DB::table('payment_webhook_events')->where('provider', 'lipila')->where('event_hash', $eventHash)->first();
            if (!hash_equals($event->payload_hash, $payloadHash)) return response()->json(['received' => false], 409);
            if ($event->processed_at) return response()->json(['received' => true]);
            try {
                // Callbacks are notifications, never authority for the amount or paid state.
                if ($operator) {
                    $status = app(OperatorPurchaseVerifier::class)->live($reference, $gateway);
                    if ($status === 'pending') return response()->json(['received' => false], 503);
                } else {
                    $result = $intent ? $payments->refresh($intent, true) : $supplierPayments->refresh($supplierAttempt, true);
                    if ($intent && $result->status === 'succeeded') {
                        $body = json_decode($request->getContent(), true);
                        $eventData = $body['data'] ?? $body;
                        if (is_array($eventData)) MobileMoney::recordNotification($result, $eventData);
                    }
                    if (!in_array($result->status, ['succeeded', 'failed', 'review'], true)) return response()->json(['received' => false], 503);
                }
                \Illuminate\Support\Facades\DB::table('payment_webhook_events')->where('id', $event->id)->update(['processed_at' => now(), 'updated_at' => now()]);
            } catch (\Throwable $e) {
                return response()->json(['received' => false], 503);
            }
        }
        return response()->json(['received' => true]);
    }
}
