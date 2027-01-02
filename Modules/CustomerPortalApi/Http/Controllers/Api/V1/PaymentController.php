<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use Modules\CustomerPortalApi\Services\MobileMoney;
use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Services\StagingCollection;
use Illuminate\Support\Facades\Cache;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use App\Models\Transxn;
use Modules\CustomerPortalApi\Http\Resources\PortalPaymentIntentResource;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\LipilaGateway;
use Modules\CustomerPortalApi\Services\LipilaPayments;
use Modules\CustomerPortalApi\Services\PaymentRequestLookup;

class PaymentController extends PortalController
{
    private function mobileCheckoutKey(Request $request, int $client, int $invoice): string
    {
        return 'mobile-checkout:'.$client.':'.$invoice.':'.hash('sha256', (string) $request->bearerToken());
    }

    private function mobileProviderAllowed(): bool
    {
        return app()->environment('staging', 'testing')
            && config('lipila.base_url') === 'https://api.lipila.dev'
            && parse_url((string) config('lipila.callback_url'), PHP_URL_HOST) === 'staging.newworldcargo.com'
            && parse_url((string) config('lipila.callback_url'), PHP_URL_SCHEME) === 'https';
    }

    public function checkout(Request $request, $invoice)
    {
        $client = $this->customerContext->requireClient();
        $bill = Transxn::whereKey($invoice)->whereHas('shipment', fn ($query) => $query->where('client_id', $client->id))->first();
        if (!$bill) return $this->problem($request, 'NOT_FOUND', 'Invoice not found.', 404);
        $shipment = $bill->shipment;
        $summary = app(\Modules\CustomerPortalApi\Services\ShipmentPaymentSummary::class)->forShipment($shipment);
        $hasPayments = \App\Models\ShipmentPaymentReceipt::where('shipment_id', $shipment->id)->whereIn('status', ['active', 'completed'])->where('refunded', false)->exists();
        $collection = !$shipment->paid && $shipment->booking_source === 'online_booking'
            && \Modules\Cargo\Services\Mobile\RiderFare::find($shipment->id)?->reported_at;
        $payable = !$collection && !$shipment->paid && (string) $summary['invoiceId'] === (string) $bill->id
            && in_array($bill->status, ['pending', 'unpaid'], true) && !$hasPayments
            && $summary['remaining']['amountMinor'] > 0 && $summary['paid']['amountMinor'] === 0
            && \Modules\CustomerPortalApi\Services\PaymentAttemptGuard::minorUnits($bill->total) === $summary['remaining']['amountMinor'];
        $mobile = app(PortalBffService::class)->isMobileRequest($request);
        $liveGateway = $mobile ? StagingCollection::forUser('customer', $this->customerContext->user()->id) : null;
        $ready = $liveGateway ? $liveGateway->ready() : config('customerportalapi.payment_provider') === 'lipila' && app(LipilaGateway::class)->ready();
        $currency = strtoupper((string) $bill->currency);
        $methods = $ready && $payable && in_array($currency, ['ZMW', 'USD'], true)
            ? ($currency === 'ZMW' ? ['mobile-money', 'card'] : ['card']) : [];
        if ($mobile) {
            $methods = ($liveGateway || $this->mobileProviderAllowed()) && in_array('mobile-money', $methods, true) ? ['mobile-money'] : [];
            $key = $this->mobileCheckoutKey($request, $client->id, $bill->id);
            if ($methods) {
                Cache::put($key, $summary['remaining']['amountMinor'], 300);
            } else {
                Cache::forget($key);
            }
        }
        return $this->success($request, [
            'invoiceId' => (string) $bill->id,
            'amount' => ['currency' => $currency, 'amountMinor' => \Modules\CustomerPortalApi\Services\PaymentAttemptGuard::minorUnits($bill->total) ?? 0],
            'methods' => $methods,
            'mobileMoneyNetworks' => in_array('mobile-money', $methods, true) ? array_keys(MobileMoney::NETWORKS) : [],
            'message' => $methods ? null : ($collection ? 'Confirm your payment to the rider before paying again.' : (!$ready ? 'Online payments are currently unavailable. Please contact your branch.'
                : ($shipment->paid ? 'This shipment is already paid.' : 'Please contact your branch to confirm the remaining bill.'))),
        ]);
    }

    public function createIntent(Request $request)
    {
        $mobile = app(PortalBffService::class)->isMobileRequest($request);
        if ($mobile && ($request->input('method') !== 'mobile-money' || $request->has('restartIntentId'))) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Use mobile money for a ZMW invoice.', 422);
        }
        if ($mobile && (!$this->mobileProviderAllowed() || config('customerportalapi.payment_provider') !== 'lipila')) {
            return $this->problem($request, 'PAYMENTS_UNAVAILABLE', 'Mobile payments are unavailable.', 503);
        }
        $validator = Validator::make($request->all(), [
            'invoiceId' => ['required', 'integer'],
            'method' => ['required', 'in:mobile-money,card'],
        ]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'A valid invoice and payment method are required.', 422, $validator->errors()->toArray());
        if (config('customerportalapi.payment_provider') !== 'lipila' && !(config('customerportalapi.payment_provider') === 'local-uat' && app()->environment(['local', 'testing']))) {
            return $this->problem($request, 'PAYMENTS_UNAVAILABLE', 'Online payments are currently unavailable. Please contact your branch.', 503);
        }

        $client = $this->customerContext->requireClient();
        $invoice = Transxn::whereKey($request->input('invoiceId'))
            ->whereHas('shipment', function ($query) use ($client) { $query->where('client_id', $client->id); })
            ->first();
        if (!$invoice) return $this->problem($request, 'NOT_FOUND', 'Invoice not found.', 404);
        if (config('customerportalapi.payment_provider') === 'lipila') {
            $liveGateway = $mobile ? StagingCollection::forUser('customer', $this->customerContext->user()->id) : null;
            if (!($liveGateway ?? app(LipilaGateway::class))->ready()) {
                return $this->problem($request, 'PAYMENTS_UNAVAILABLE', 'Online payments are currently unavailable. Please contact your branch.', 503);
            }
            $phone = LipilaGateway::normalizePhone($request->input('phone'));
            if ($phone === null) {
                return $this->problem($request, 'VALIDATION_FAILED', 'Please enter a valid payment phone number.', 422);
            }
            $input = $request->all();
            $input['phone'] = $phone;
            if ($request->hasHeader('Idempotency-Key') && $request->has('idempotencyKey')
                && $request->header('Idempotency-Key') !== $request->input('idempotencyKey')) {
                return $this->problem($request, 'VALIDATION_FAILED', 'Payment request identifiers must match.', 422);
            }
            $input['idempotencyKey'] = $request->header('Idempotency-Key', $request->input('idempotencyKey'));
            $rules = ['idempotencyKey' => [$mobile ? 'required' : 'nullable', 'uuid']]
                + LipilaGateway::collectionInputRules($request->input('method') === 'card' ? 'card' : 'mobile-money');
            if ($mobile && array_key_exists('network', $input)) {
                if (is_string($input['network'])) $input['network'] = strtolower(trim($input['network']));
                $rules['network'] = ['required', 'string', 'in:'.implode(',', array_keys(MobileMoney::NETWORKS))];
            }
            $rules['restartIntentId'] = ['sometimes', 'required', 'uuid'];
            $rules['restartAcknowledged'] = [$request->has('restartIntentId') ? 'required' : 'sometimes', 'accepted'];
            $validation = Validator::make($input, $rules);
            if ($validation->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'Please check your payment details.', 422, $validation->errors()->toArray());
            try {
                $reviewedMinor = $mobile ? (int) Cache::get($this->mobileCheckoutKey($request, $client->id, $invoice->id), 0) : null;
                $intent = ($liveGateway ? new LipilaPayments($liveGateway) : app(LipilaPayments::class))->create($invoice, (int) $client->id,
                    array_merge($validation->validated(), ['method' => $request->input('method')]), null, $reviewedMinor);
                return $this->success($request, (new PortalPaymentIntentResource($intent))->resolve($request), 201);
            } catch (\Illuminate\Validation\ValidationException $e) {
                return $this->problem($request, 'INVOICE_NOT_PAYABLE', collect($e->errors())->flatten()->first(), 422, $e->errors());
            }
        }
        if (in_array($invoice->status, Transxn::settledStatuses(), true)) {
            return $this->problem($request, 'INVOICE_NOT_PAYABLE', 'This invoice is already settled.', 422);
        }

        $existingIntent = PortalPaymentIntent::where('client_id', $client->id)
            ->where('invoice_id', $invoice->id)
            ->whereIn('status', ['requires_action', 'processing', 'pending', 'succeeded', 'confirmed', 'completed'])
            ->latest('id')
            ->first();
        if ($existingIntent) {
            return $this->success($request, (new PortalPaymentIntentResource($existingIntent))->resolve($request));
        }

        $provider = trim((string) config('customerportalapi.payment_provider', ''));
        if ($provider === '') {
            return $this->problem($request, 'PAYMENT_PROVIDER_NOT_CONFIGURED', 'Payment processing is not enabled in this environment.', 503, [], true);
        }

        $amountMinor = max(0, (int) round(((float) $invoice->total) * 100));
        if ($amountMinor < 1) {
            return $this->problem($request, 'INVOICE_NOT_PAYABLE', 'This invoice does not have an outstanding amount.', 422);
        }
        $currency = strtoupper((string) ($invoice->currency ?: 'USD'));
        $providerPayload = $this->createProviderIntent($provider, [
            'intentId' => (string) Str::uuid(),
            'invoiceId' => (string) $invoice->id,
            'invoiceNumber' => (string) $invoice->receipt_number,
            'shipmentId' => (string) optional($invoice->shipment)->id,
            'shipmentCode' => (string) optional($invoice->shipment)->code,
            'customerId' => (string) $client->id,
            'method' => $request->input('method'),
            'currency' => $currency,
            'amountMinor' => $amountMinor,
        ]);

        $intent = PortalPaymentIntent::create([
            'intent_id' => $providerPayload['intentId'],
            'client_id' => $client->id,
            'invoice_id' => $invoice->id,
            'method' => $request->input('method'),
            'status' => $providerPayload['status'],
            'currency' => $currency,
            'amount_minor' => $amountMinor,
            'provider_reference' => $providerPayload['providerReference'],
            'client_token' => $providerPayload['clientToken'],
            'revision' => 1,
        ]);
        if (in_array($intent->status, ['succeeded', 'confirmed', 'completed'], true)) {
            $invoice->status = 'completed';
            $invoice->save();
        }
        return $this->success($request, (new PortalPaymentIntentResource($intent))->resolve($request), 201);
    }

    public function showIntent(Request $request, $intent)
    {
        $model = PortalPaymentIntent::where('intent_id', $intent)
            ->where('client_id', $this->customerContext->requireClient()->id)
            ->first();
        if (!$model) return $this->problem($request, 'NOT_FOUND', 'Payment intent not found.', 404);
        if (!Transxn::whereKey($model->invoice_id)->when($model->shipment_id, fn ($query) => $query->where('shipment_id', $model->shipment_id))
            ->whereHas('shipment', function ($query) use ($model) { $query->where('client_id', $model->client_id); })->exists()) {
            return $this->problem($request, 'NOT_FOUND', 'Payment intent not found.', 404);
        }
        $liveGateway = StagingCollection::forReference($model->intent_id, 'customer');
        if ($model->provider === 'lipila' && ($liveGateway ?? app(LipilaGateway::class))->configured()
            && (!app(PortalBffService::class)->isMobileRequest($request) || $this->mobileProviderAllowed())) {
            try {
                $model = ($liveGateway ? new LipilaPayments($liveGateway) : app(LipilaPayments::class))->refresh($model);
            } catch (\Throwable $e) {
                Log::warning('Lipila status check deferred.', ['intent_id' => $model->intent_id, 'exception' => get_class($e)]);
            }
        }
        return $this->success($request, (new PortalPaymentIntentResource($model))->resolve($request));
    }

    public function latestIntent(Request $request, $invoice)
    {
        $model = PortalPaymentIntent::where('invoice_id', $invoice)
            ->where('client_id', $this->customerContext->requireClient()->id)->latest('id')->first();
        if (!$model) return $this->success($request, null);
        return $this->showIntent($request, $model->intent_id);
    }

    // Read-only recovery by the exact client-generated UUID. A missing
    // request does not prove a timed-out POST will never arrive.
    public function requestIntent(Request $request, $invoice, string $requestKey)
    {
        $client = $this->customerContext->requireClient();
        if (!Transxn::whereKey($invoice)->whereHas('shipment', fn ($query) => $query->where('client_id', $client->id))->exists()) {
            return $this->problem($request, 'NOT_FOUND', 'Invoice not found.', 404);
        }
        if (!Str::isUuid($requestKey)) return $this->problem($request, 'VALIDATION_FAILED', 'Invalid payment request.', 422);
        $model = app(PaymentRequestLookup::class)->find((int) $client->id, $requestKey);
        if (!$model || (string) $model->invoice_id !== (string) $invoice) {
            return $this->success($request, null);
        }
        return $this->showIntent($request, $model->intent_id);
    }

    private function createProviderIntent(string $provider, array $payload): array
    {
        $defaults = [
            'intentId' => $payload['intentId'],
            'status' => 'requires_action',
            'providerReference' => null,
            'clientToken' => null,
        ];

        if ($provider === 'local-uat' && app()->environment(['local', 'testing'])) {
            return [
                'intentId' => $payload['intentId'],
                'status' => 'succeeded',
                'providerReference' => 'LOCAL-UAT-' . strtoupper(substr(str_replace('-', '', $payload['intentId']), 0, 12)),
                'clientToken' => null,
            ];
        }

        $webhookUrl = trim((string) config('customerportalapi.payment_webhook_url', ''));
        if ($webhookUrl === '') {
            return $defaults;
        }

        $request = Http::timeout(15)->acceptJson();
        $token = trim((string) config('customerportalapi.payment_webhook_token', ''));
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        try {
            $response = $request->post($webhookUrl, array_merge($payload, ['provider' => $provider]));
            if (!$response->successful()) {
                Log::warning('Customer portal payment provider returned a non-success response.', [
                    'provider' => $provider,
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 500),
                ]);
                return $defaults;
            }

            $data = $response->json();
            return [
                'intentId' => (string) ($data['intentId'] ?? $payload['intentId']),
                'status' => (string) ($data['status'] ?? 'requires_action'),
                'providerReference' => isset($data['providerReference']) ? (string) $data['providerReference'] : null,
                'clientToken' => isset($data['clientToken']) ? (string) $data['clientToken'] : null,
            ];
        } catch (\Throwable $exception) {
            Log::warning('Customer portal payment provider could not create an intent.', [
                'provider' => $provider,
                'error' => $exception->getMessage(),
            ]);
            return $defaults;
        }
    }
}
