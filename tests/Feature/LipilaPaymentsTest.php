<?php

namespace Tests\Feature;

use App\Services\PaymentReconciliation;
use App\Models\User;
use App\Models\Transxn;
use App\Models\ShipmentPaymentReceipt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Shipment;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Modules\CustomerPortalApi\Services\LipilaGateway;
use Modules\CustomerPortalApi\Services\LipilaPayments;
use Tests\TestCase;

class LipilaPaymentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['lipila.enabled' => true, 'lipila.secret_key' => 'test-key', 'lipila.webhook_secret' => base64_encode(str_repeat('x', 32)), 'customerportalapi.payment_provider' => 'lipila']);
    }

    private function invoice(string $currency = 'ZMW'): Transxn
    {
        $user = User::create(['name' => 'Customer', 'email' => 'lipila@example.test', 'password' => bcrypt('test'), 'role' => 4, 'verified' => true]);
        $client = Client::create(['user_id' => $user->id, 'code' => 1, 'name' => 'Customer', 'email' => $user->email, 'responsible_mobile' => '000']);
        $this->actingAs($user, 'web');
        $shipment = Shipment::create(['client_id' => $client->id, 'code' => 'LIP-TEST', 'status_id' => Shipment::PENDING_STATUS, 'type' => Shipment::DROPOFF, 'shipping_date' => now()->toDateString()]);
        return Transxn::create(['shipment_id' => $shipment->id, 'receipt_number' => 'REC-LIP', 'total' => 100, 'currency' => $currency, 'status' => 'pending']);
    }

    private function start(Transxn $invoice): PortalPaymentIntent
    {
        return app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, ['method' => 'mobile-money', 'phone' => '260972827372']);
    }

    private function pending(): void
    {
        Http::fake(fn ($request) => Http::response(['referenceId' => $request['referenceId'], 'status' => 'Pending', 'identifier' => 'TEST-ID']));
    }

    public function test_status_get_does_not_advertise_an_empty_json_body(): void
    {
        Http::fake(['*' => Http::response(['status' => 'Pending'])]);
        app(LipilaGateway::class)->status('test-reference');
        Http::assertSent(fn ($request) => $request->method() === 'GET'
            && !$request->hasHeader('Content-Type')
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('x-api-key', 'test-key')
            && $request['referenceId'] === 'test-reference');
    }

    public function test_verified_live_host_uses_public_collection_api_and_rejects_unknown_hosts(): void
    {
        config(['lipila.base_url' => 'https://blz.lipila.io']);
        $gateway = app(LipilaGateway::class);
        $this->assertTrue($gateway->configured());
        $invoice = $this->invoice(); $this->pending(); $this->start($invoice);
        Http::assertSent(fn ($request) => $request->url() === 'https://blz.lipila.io/api/v1/collections/mobile-money'
            && $request->method() === 'POST' && $request['amount'] === 100 && $request['accountNumber'] === '260972827372');
        config(['lipila.base_url' => 'https://untrusted.example']);
        $this->assertFalse($gateway->configured());
    }

    public function test_staff_collection_records_cashier_and_extra_charges_only_once_after_confirmation(): void
    {
        $invoice = $this->invoice();
        $invoice->online_payment_details = ['base_minor' => 9000, 'charges' => [['description' => 'Handling', 'amount_minor' => 1000, 'sort_order' => 0]]];
        $invoice->save();
        $this->pending();
        $actor = auth()->id();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $intent = app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, ['method' => 'mobile-money', 'phone' => '260972827372'], $actor);
        $this->assertDatabaseCount('shipment_charge_lines', 0);
        $this->complete($intent); $this->complete($intent->fresh());
        $this->assertDatabaseCount('shipment_charge_lines', 1);
        $this->assertDatabaseHas('shipment_charge_lines', ['amount' => 10, 'currency' => 'ZMW']);
        $this->assertDatabaseHas('shipment_payment_receipts', ['user_id' => $actor, 'amount' => 100]);
        $this->assertEquals(90, \App\Models\NwcReceipt::where('shipment_id', $invoice->shipment_id)->firstOrFail()->bill_kwacha);
    }

    public function test_staff_endpoint_respects_permission_and_disabled_collection(): void
    {
        $invoice = $this->invoice();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) {
            $mock->shouldReceive('canOperate')->andReturn(false);
        });
        $this->postJson('/shipment-online-payment/' . $invoice->shipment_id, [])->assertForbidden();
        $this->getJson('/shipment-online-payment/' . $invoice->shipment_id)->assertForbidden();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) {
            $mock->shouldReceive('canOperate')->andReturn(true);
        });
        config(['lipila.enabled' => false]);
        $this->postJson('/shipment-online-payment/' . $invoice->shipment_id, [])->assertStatus(503);
        $this->assertDatabaseCount('customer_portal_payment_intents', 0);
    }

    public function test_staff_collection_requires_network_and_exactly_ten_local_digits(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $url = '/shipment-online-payment/' . $invoice->shipment_id;
        $payload = ['network' => 'mtn', 'phone' => '0972827372', 'idempotencyKey' => (string) \Illuminate\Support\Str::uuid(), 'final_total' => '100.00'];
        foreach (['097282737', '09728273721', '260972827372', '0972 827372', '0612345678', '097282737a'] as $phone) {
            $this->postJson($url, array_merge($payload, ['phone' => $phone]))->assertStatus(422)->assertJsonValidationErrors('phone');
        }
        $this->postJson($url, array_merge($payload, ['network' => null]))->assertStatus(422)->assertJsonValidationErrors('network');
        $this->postJson($url, array_merge($payload, ['network' => 'unknown']))->assertStatus(422)->assertJsonValidationErrors('network');
        $this->assertDatabaseCount('customer_portal_payment_intents', 0);
        Http::assertNothingSent();
    }

    public function test_staff_endpoint_resumes_existing_attempt_without_second_prompt(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) {
            $mock->shouldReceive('canOperate')->andReturn(true);
        });
        $payload = ['phone' => '0972827372', 'network' => 'mtn', 'idempotencyKey' => (string) \Illuminate\Support\Str::uuid(), 'final_total' => '100.00'];
        $url = '/shipment-online-payment/' . $invoice->shipment_id;
        $this->postJson($url, $payload)->assertCreated();
        $this->postJson($url, $payload)->assertCreated();
        $this->getJson($url)->assertOk()->assertJsonPath('canPrompt', false)->assertJsonPath('paid', false);
        $this->getJson($url)->assertOk()->assertJsonPath('canSwitchOffline', false);
        $this->assertDatabaseCount('customer_portal_payment_intents', 1);
        $this->assertSame('mtn', PortalPaymentIntent::first()->billing_snapshot['network']);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_switch_to_cash_requires_confirmed_failure_and_never_cancels_pending_payment_locally(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $url = '/shipment-online-payment/' . $invoice->shipment_id;
        $this->getJson($url)->assertOk()->assertJsonPath('canSwitchOffline', false);
        $this->assertSame('processing', $intent->fresh()->status);
        $this->complete($intent, ['status' => 'Failed']);
        config(['lipila.enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('canSwitchOffline', true);
        $this->assertDatabaseCount('shipment_payment_receipts', 0);
    }

    public function test_successful_online_payment_cannot_switch_to_cash(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice); $this->complete($intent);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $this->getJson('/shipment-online-payment/' . $invoice->shipment_id)->assertOk()->assertJsonPath('canSwitchOffline', false)->assertJsonPath('paid', true);
    }

    public function test_acknowledged_cash_override_preserves_pending_attempt_and_late_success_requires_reconciliation(): void
    {
        $invoice = $this->invoice(); $invoice->shipment->update(['amount_to_be_collected' => 100]);
        $this->pending(); $intent = $this->start($invoice);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $this->mock(\Modules\Cargo\Services\BranchAccessService::class, function ($mock) {
            $mock->shouldReceive('currencyFor')->andReturn('ZMW'); $mock->shouldReceive('branchIdFor')->andReturn(null);
        });
        $url = '/shipment-online-payment/' . $invoice->shipment_id . '/cash-override';
        $payload = ['intentId' => $intent->intent_id, 'acknowledged' => true, 'reason' => 'Customer declined the prompt and agreed to cash'];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('canSwitchOffline', true)->assertJsonPath('cashOverride', true)->assertJsonPath('canPrompt', false);
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame('processing', $intent->fresh()->status);
        $this->assertEquals(auth()->id(), $intent->fresh()->cash_override_by);
        $this->assertDatabaseCount('shipment_payment_receipts', 0);
        $request = Request::create('/', 'POST', ['shipment_id' => $invoice->shipment_id, 'final_total' => 100,
            'method_of_payment' => ['cash_payment'], 'payment_amount' => [100]]);
        $response = app(\Modules\Cargo\Http\Controllers\ShipmentController::class)->markAsPaid($request, app(\App\Services\AuditLogService::class));
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
        $this->complete($intent);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertStringContainsString('cash override', $intent->fresh()->review_reason);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
        $this->assertEquals(1, $invoice->shipment->fresh()->paid);
    }

    public function test_cash_override_needs_permission_acknowledgement_and_current_attempt(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $url = '/shipment-online-payment/' . $invoice->shipment_id . '/cash-override';
        $payload = ['intentId' => $intent->intent_id, 'acknowledged' => true, 'reason' => 'Customer requested cash'];
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(false); });
        $this->postJson($url, $payload)->assertForbidden();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $this->postJson($url, array_merge($payload, ['acknowledged' => false]))->assertStatus(422);
        $this->postJson($url, array_merge($payload, ['intentId' => (string) \Illuminate\Support\Str::uuid()]))->assertStatus(409);
        $this->assertNull($intent->fresh()->cash_override_at);
        $this->complete($intent);
        $this->postJson($url, $payload)->assertStatus(409);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
    }

    public function test_pending_override_allows_only_cash_not_another_manual_mobile_payment(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $intent->update(['cash_override_at' => now(), 'cash_override_by' => auth()->id(), 'cash_override_reason' => 'Customer agreed to cash']);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $request = Request::create('/', 'POST', ['shipment_id' => $invoice->shipment_id, 'final_total' => 100,
            'method_of_payment' => ['airtel'], 'payment_amount' => [100]]);
        $response = app(\Modules\Cargo\Http\Controllers\ShipmentController::class)->markAsPaid($request, app(\App\Services\AuditLogService::class));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertDatabaseCount('shipment_payment_receipts', 0);
    }

    public function test_online_success_before_cash_still_settles_once_despite_override(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $intent->update(['cash_override_at' => now(), 'cash_override_by' => auth()->id(), 'cash_override_reason' => 'Agreed cash, not recorded yet']);
        $this->complete($intent);
        $this->assertSame('succeeded', $intent->fresh()->status);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $request = Request::create('/', 'POST', ['shipment_id' => $invoice->shipment_id, 'final_total' => 100,
            'method_of_payment' => ['cash_payment'], 'payment_amount' => [100]]);
        $response = app(\Modules\Cargo\Http\Controllers\ShipmentController::class)->markAsPaid($request, app(\App\Services\AuditLogService::class));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('SHIPMENT_ALREADY_PAID', $response->getData(true)['error']);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
    }

    public function test_cash_override_rolls_back_when_audit_cannot_be_written(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $this->mock(\App\Services\AuditLogService::class, function ($mock) { $mock->shouldReceive('createLog')->andThrow(new \RuntimeException('Audit unavailable')); });
        $this->postJson('/shipment-online-payment/' . $invoice->shipment_id . '/cash-override', [
            'intentId' => $intent->intent_id, 'acknowledged' => true, 'reason' => 'Customer agreed to pay cash',
        ])->assertStatus(500);
        $this->assertNull($intent->fresh()->cash_override_at);
        $this->assertTrue(app(\Modules\CustomerPortalApi\Services\PaymentAttemptGuard::class)->blocksCash($invoice->shipment_id));
    }

    private function restartFixture(): array
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $intent->update(['cash_override_at' => now(), 'cash_override_by' => auth()->id(), 'cash_override_reason' => 'Customer agreed to cash']);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        return [$invoice, $intent, '/shipment-online-payment/' . $invoice->shipment_id, [
            'phone' => '0972827372', 'network' => 'airtel', 'final_total' => 100,
            'idempotencyKey' => (string) \Illuminate\Support\Str::uuid(),
            'restartIntentId' => $intent->intent_id, 'restartAcknowledged' => true,
        ]];
    }

    public function test_customer_timed_out_restart_is_idempotent_and_late_payments_are_reconciled(): void
    {
        $invoice = $this->invoice(); $this->pending(); $old = $this->start($invoice);
        $old->update(['created_at' => now()->subMinutes(6)]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($request) => Http::response(['referenceId' => $request['referenceId'], 'status' => 'Pending', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100]));
        $input = ['method' => 'mobile-money', 'phone' => '260972827372', 'restartIntentId' => $old->intent_id,
            'restartAcknowledged' => true, 'idempotencyKey' => (string) \Illuminate\Support\Str::uuid()];
        $service = app(LipilaPayments::class);
        $new = $service->create($invoice, (int) $invoice->shipment->client_id, $input);
        $replay = $service->create($invoice, (int) $invoice->shipment->client_id, $input);
        $this->assertEquals($new->id, $replay->id);
        $this->assertEquals($new->id, $old->fresh()->superseded_by);
        $this->assertSame('processing', $old->fresh()->status);
        $this->assertFalse($service->customerCanRestart($new));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->complete($old); $this->complete($new);
        $this->assertSame('succeeded', $old->fresh()->status);
        $this->assertSame('review', $new->fresh()->status);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
        $receipt = ShipmentPaymentReceipt::first();
        $this->getJson('/api/v1/shipments/' . $invoice->shipment_id . '/receipts/payment-' . $receipt->id)
            ->assertOk()->assertJsonPath('data.mimeType', 'text/html;charset=utf-8');
    }

    public function test_customer_retry_checks_provider_and_returns_success_without_a_new_charge(): void
    {
        $invoice = $this->invoice(); $this->pending(); $old = $this->start($invoice);
        $old->update(['created_at' => now()->subMinutes(6)]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($request) => Http::response(['referenceId' => $request['referenceId'], 'status' => 'Successful', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100]));
        $result = app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, [
            'method' => 'mobile-money', 'phone' => '260972827372', 'restartIntentId' => $old->intent_id, 'restartAcknowledged' => true,
        ]);
        $this->assertSame('succeeded', $result->status);
        $this->assertCount(0, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->assertDatabaseCount('customer_portal_payment_intents', 1);
    }

    public function test_customer_retry_requires_timeout_acknowledgement_and_a_verified_status(): void
    {
        $invoice = $this->invoice(); $this->pending(); $old = $this->start($invoice);
        $input = ['method' => 'mobile-money', 'phone' => '260972827372', 'restartIntentId' => $old->intent_id, 'restartAcknowledged' => true];
        foreach (['too_soon', 'no_acknowledgement', 'unknown_status', 'staff_attempt'] as $case) {
            $old->update(['created_at' => $case === 'too_soon' ? now() : now()->subMinutes(6), 'initiated_by' => $case === 'staff_attempt' ? auth()->id() : null]);
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['*' => Http::response([], 503)]);
            try {
                app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, array_merge($input, ['restartAcknowledged' => $case !== 'no_acknowledgement']));
                $this->fail('Unsafe retry allowed: ' . $case);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $this->assertNotEmpty($exception->errors());
            }
            $this->assertNull($old->fresh()->superseded_by);
            $this->assertDatabaseCount('customer_portal_payment_intents', 1);
            $this->assertCount(0, Http::recorded(fn ($request) => $request->method() === 'POST'));
        }
    }

    public function test_customer_endpoint_accepts_retry_only_for_own_invoice_with_acknowledgement(): void
    {
        $this->withSession(['_token' => 'retry-test-token'])->withHeader('X-CSRF-Token', 'retry-test-token');
        $invoice = $this->invoice(); $this->pending(); $old = $this->start($invoice);
        $old->update(['created_at' => now()->subMinutes(6)]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn ($request) => Http::response(['referenceId' => $request['referenceId'], 'status' => 'Pending', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100]));
        $input = ['invoiceId' => $invoice->id, 'method' => 'mobile-money', 'phone' => '0972827372', 'restartIntentId' => $old->intent_id];
        $this->postJson('/api/v1/payments/intents', $input)->assertStatus(422);
        $this->postJson('/api/v1/payments/intents', $input + ['restartAcknowledged' => true])->assertCreated();
        $other = User::create(['name' => 'Other', 'email' => 'other-retry@example.test', 'password' => bcrypt('test'), 'role' => 4, 'verified' => true]);
        Client::create(['user_id' => $other->id, 'code' => 2, 'name' => 'Other', 'email' => $other->email]);
        $this->actingAs($other, 'web')->postJson('/api/v1/payments/intents', $input + ['restartAcknowledged' => true])->assertNotFound();
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_staff_restart_creates_one_new_attempt_and_replay_never_sends_twice(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        $this->getJson($url)->assertOk()->assertJsonPath('canRestart', true);
        $this->postJson($url, $input)->assertCreated();
        $new = PortalPaymentIntent::latest('id')->first();
        $this->assertNotEquals($old->id, $new->id);
        $this->assertEquals($new->id, $old->fresh()->superseded_by);
        $this->assertSame('processing', $old->fresh()->status);
        $this->postJson($url, $input)->assertCreated();
        $this->postJson($url, array_merge($input, ['idempotencyKey' => (string) \Illuminate\Support\Str::uuid()]))->assertStatus(422);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->getJson($url)->assertOk()->assertJsonPath('canRestart', false)->assertJsonPath('canSwitchOffline', false);
        $this->complete($new); $this->complete($old);
        $this->assertSame('succeeded', $new->fresh()->status);
        $this->assertSame('review', $old->fresh()->status);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
    }

    public function test_old_prompt_success_before_replacement_success_still_creates_only_one_receipt(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        $this->postJson($url, $input)->assertCreated();
        $new = PortalPaymentIntent::latest('id')->first();
        $this->complete($old); $this->complete($new);
        $this->assertSame('succeeded', $old->fresh()->status);
        $this->assertSame('review', $new->fresh()->status);
        $this->assertDatabaseCount('shipment_payment_receipts', 1);
    }

    public function test_restart_requires_acknowledgement_permission_and_unpaid_bill(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        $this->postJson($url, array_merge($input, ['restartAcknowledged' => false]))->assertStatus(422);
        $withoutAcknowledgement = $input;
        unset($withoutAcknowledgement['restartAcknowledged']);
        $this->postJson($url, $withoutAcknowledgement)->assertStatus(422);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(false); });
        $this->postJson($url, $input)->assertForbidden();
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        ShipmentPaymentReceipt::create(['shipment_id' => $invoice->shipment_id, 'amount' => 10, 'currency' => 'ZMW', 'status' => 'active', 'refunded' => false, 'method_of_payment' => 'cash_payment']);
        $this->getJson($url)->assertOk()->assertJsonPath('canRestart', false);
        $this->postJson($url, $input)->assertStatus(422);
        $this->assertNull($old->fresh()->superseded_by);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_restart_audit_failure_rolls_back_without_sending_prompt(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        $this->mock(\App\Services\AuditLogService::class, function ($mock) { $mock->shouldReceive('createLog')->andThrow(new \RuntimeException('Audit unavailable')); });
        $this->postJson($url, $input)->assertStatus(500);
        $this->assertNull($old->fresh()->superseded_by);
        $this->assertDatabaseCount('customer_portal_payment_intents', 1);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_customer_cannot_use_staff_restart_override(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        try {
            app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, [
                'method' => 'mobile-money', 'phone' => '260972827372',
                'restartIntentId' => $old->intent_id, 'restartAcknowledged' => true,
            ]);
            $this->fail('Customer restarted a staff-only attempt.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('payment', $e->errors());
        }
        $this->assertNull($old->fresh()->superseded_by);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_failed_replacement_does_not_reactivate_superseded_prompt_but_review_blocks(): void
    {
        [$invoice, $old, $url, $input] = $this->restartFixture();
        $this->postJson($url, $input)->assertCreated();
        $new = PortalPaymentIntent::latest('id')->first();
        $new->update(['status' => 'failed']);
        $this->getJson($url)->assertOk()->assertJsonPath('canPrompt', true)->assertJsonPath('canRestart', false);
        $old->update(['status' => 'review']);
        $this->getJson($url)->assertOk()->assertJsonPath('canPrompt', false)->assertJsonPath('canRestart', false)->assertJsonPath('canSwitchOffline', false);
    }

    public function test_staff_prepares_authoritative_bill_with_discount_and_fees_without_marking_paid(): void
    {
        $invoice = $this->invoice(); $shipment = $invoice->shipment;
        $invoice->delete(); $shipment->update(['amount_to_be_collected' => 5]);
        \App\Models\CurrencyExchangeRate::create(['from_currency' => 'USD', 'to_currency' => 'ZMW', 'exchange_rate' => 20]);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) { $mock->shouldReceive('canOperate')->andReturn(true); });
        $this->mock(\Modules\Cargo\Services\BranchAccessService::class, function ($mock) {
            $mock->shouldReceive('currencyFor')->andReturn('ZMW');
            $mock->shouldReceive('branchIdFor')->andReturn(null);
        });
        $bill = app(\Modules\Cargo\Services\StaffOnlinePaymentBill::class)->prepare($shipment->id, auth()->user(), [
            'final_total' => '108.00', 'discount_type' => 'percent', 'discount_value' => 10,
            'charges' => [['description' => 'Handling', 'amount' => '20.00']],
        ]);
        $this->assertEquals(108, $bill->total);
        $this->assertEquals(10000, $bill->online_payment_details['base_minor']);
        $this->assertSame('pending', $bill->status);
        $this->assertFalse((bool) $shipment->fresh()->paid);
        $this->assertDatabaseCount('shipment_payment_receipts', 0);
        $this->assertDatabaseCount('shipment_charge_lines', 0);
    }

    private function complete(PortalPaymentIntent $intent, array $overrides = []): void
    {
        $intent->update(['last_checked_at' => null]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(array_merge(['referenceId' => $intent->intent_id, 'status' => 'Successful', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100], $overrides))]);
        app(LipilaPayments::class)->refresh($intent);
    }

    public function test_pending_is_not_paid_and_repeat_attempts_do_not_collect_twice(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $intent = $this->start($invoice);
        $second = $this->start($invoice);
        $this->assertSame($intent->id, $second->id);
        $this->assertSame('processing', $intent->status);
        $this->assertSame('pending', $invoice->fresh()->status);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['amount'] === 100 && $request['currency'] === 'ZMW' && $request['accountNumber'] === '260972827372');
    }

    public function test_confirmed_payment_records_receipt_and_settles_only_once(): void
    {
        config(['messaging.activation_ready' => true]);
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Mail::fake();
        \App\Models\MessagingSetting::create(['id' => 1, 'email_enabled' => true]);
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->assertSame(0, \App\Models\OutboundMessage::count());
        $this->complete($intent); $this->complete($intent->fresh());
        $this->assertSame('succeeded', $intent->fresh()->status);
        $this->assertSame('completed', $invoice->fresh()->status);
        $this->assertEquals(1, $invoice->shipment->fresh()->paid);
        $this->assertSame(1, ShipmentPaymentReceipt::count());
        $this->assertSame(1, \App\Models\OutboundMessage::count());
        $this->assertSame('ZMW 100.00', \App\Models\OutboundMessage::sole()->content['details']['Amount received']);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        $this->assertDatabaseHas('shipment_payment_receipts', ['amount' => 100, 'currency' => 'ZMW']);
        $this->getJson('/api/v1/shipments/' . $invoice->shipment_id . '/payments')->assertOk()->assertJsonPath('data.remaining.amountMinor', 0)->assertJsonCount(1, 'data.receipts');
    }

    public function test_wrong_amount_currency_or_concurrent_cash_payment_goes_to_review(): void
    {
        config(['messaging.activation_ready' => true]);
        \Illuminate\Support\Facades\Queue::fake();
        \App\Models\MessagingSetting::create(['id' => 1, 'email_enabled' => true]);
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->complete($intent, ['amount' => 99]);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
        $this->assertSame(0, \App\Models\OutboundMessage::count());
    }

    public function test_changed_bill_is_not_overwritten_by_confirmation(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $invoice->update(['status' => 'completed']);
        $this->complete($intent);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
    }

    public function test_unknown_response_does_not_allow_another_collection(): void
    {
        $invoice = $this->invoice(); Http::fake(['*' => Http::response([], 500)]);
        $intent = $this->start($invoice); $this->start($invoice);
        $this->assertSame('processing', $intent->status); Http::assertSentCount(2);
    }

    public function test_usd_mobile_money_and_part_paid_invoices_are_blocked(): void
    {
        $invoice = $this->invoice('USD'); Http::fake();
        try { $this->start($invoice); $this->fail('USD mobile money should be rejected.'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('method', $e->errors()); }
        $invoice->update(['currency' => 'ZMW', 'status' => 'partially_paid']);
        try { $this->start($invoice); $this->fail('Partial invoice should be rejected.'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('invoiceId', $e->errors()); }
        Http::assertNothingSent();
    }

    public function test_signature_requires_raw_body_correct_secret_and_recent_timestamp(): void
    {
        $body = '{"referenceId":"test"}'; $time = (string) time();
        $signature = 'v1,' . base64_encode(hash_hmac('sha256', 'event.' . $time . '.' . $body, str_repeat('x', 32), true));
        $request = Request::create('/', 'POST', [], [], [], [], $body);
        $request->headers->add(['webhook-id' => 'event', 'webhook-timestamp' => $time, 'webhook-signature' => 'v1,invalid ' . $signature]);
        $this->assertTrue(app(LipilaGateway::class)->verifyWebhook($request));
        $request->headers->set('webhook-timestamp', (string) (time() - 301));
        $this->assertFalse(app(LipilaGateway::class)->verifyWebhook($request));
        $this->postJson('/api/v1/payments/lipila/webhook', ['referenceId' => 'test'])->assertUnauthorized();
    }

    public function test_checkout_redirects_are_restricted_to_hosted_provider(): void
    {
        $gateway = app(LipilaGateway::class);
        $this->assertNull($gateway->checkoutUrl('https://checkout.primenetpay.com.evil.test/path'));
        $this->assertNull($gateway->checkoutUrl('javascript:alert(1)'));
        $this->assertSame('https://checkout.primenetpay.com/path', $gateway->checkoutUrl('https://checkout.primenetpay.com/path'));
    }

    public function test_card_uses_hosted_checkout_and_invoice_currency(): void
    {
        $invoice = $this->invoice('USD');
        Http::fake(fn ($request) => Http::response([
            'referenceId' => $request['collectionRequest']['referenceId'] ?? $request['referenceId'],
            'status' => 'Pending', 'cardRedirectionUrl' => 'https://checkout.primenetpay.com/test',
        ]));
        $intent = app(LipilaPayments::class)->create($invoice, (int) $invoice->shipment->client_id, [
            'method' => 'card', 'phone' => '263771234567',
            'billing' => ['firstName' => 'Test', 'lastName' => 'Customer', 'email' => 'test@example.test', 'city' => 'Harare', 'country' => 'ZW', 'address' => '1 Test Street', 'zip' => '00000'],
        ]);
        $this->assertSame('requires_action', $intent->status);
        $this->assertSame('https://checkout.primenetpay.com/test', $intent->checkout_url);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['collectionRequest']['currency'] === 'USD'
            && $request['customerInfo']['phoneNumber'] === '263771234567'
            && $request['collectionRequest']['referenceData'] === $intent->intent_id
            && $request['collectionRequest']['backUrl'] === config('lipila.return_url')
            && $request['collectionRequest']['amount'] === 100);
    }

    public function test_customer_checkout_uses_invoice_currency_and_server_amount(): void
    {
        $invoice = $this->invoice();
        $url = '/api/v1/payments/invoices/' . $invoice->id . '/checkout';
        $this->getJson($url)->assertOk()->assertJsonPath('data.amount.amountMinor', 10000)
            ->assertJsonPath('data.amount.currency', 'ZMW')->assertJsonPath('data.methods', ['mobile-money', 'card']);
        $invoice->update(['currency' => 'USD']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.amount.currency', 'USD')->assertJsonPath('data.methods', ['card']);
        $invoice->update(['status' => 'completed']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.methods', []);
    }

    public function test_checkout_is_owner_scoped_and_disabled_provider_is_not_offered(): void
    {
        $invoice = $this->invoice();
        $url = '/api/v1/payments/invoices/' . $invoice->id . '/checkout';
        config(['lipila.enabled' => false]);
        $this->getJson($url)->assertOk()->assertJsonPath('data.methods', []);
        $other = User::create(['name' => 'Other', 'email' => 'other-checkout@example.test', 'password' => bcrypt('test'), 'role' => 4, 'verified' => true]);
        Client::create(['user_id' => $other->id, 'code' => 2, 'name' => 'Other', 'email' => $other->email, 'responsible_mobile' => '000']);
        $this->actingAs($other, 'web')->getJson($url)->assertNotFound();
    }

    public function test_checkout_does_not_offer_partial_or_stale_invoices(): void
    {
        $invoice = $this->invoice();
        $url = '/api/v1/payments/invoices/' . $invoice->id . '/checkout';
        ShipmentPaymentReceipt::create(['shipment_id' => $invoice->shipment_id, 'amount' => 10, 'currency' => 'ZMW', 'status' => 'active', 'refunded' => false, 'method_of_payment' => 'cash_payment']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.methods', []);
        Transxn::create(['shipment_id' => $invoice->shipment_id, 'receipt_number' => 'REC-NEW', 'total' => 120, 'currency' => 'ZMW', 'status' => 'pending']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.methods', []);
    }

    public function test_payment_reconciliation_tracks_failure_then_recovery_without_reissuing_a_charge(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $first = $this->start($invoice);
        $matches = fn ($key) => PaymentReconciliation::filter(Transxn::query(), null, $key)->count();
        $this->assertSame(1, $matches('pending'));
        $this->assertSame(1, $matches('outstanding'));
        $this->assertSame(0, $matches('follow_up'));
        $this->complete($first, ['status' => 'Failed']);
        $this->assertSame(1, $matches('follow_up'));
        $this->assertSame(0, ShipmentPaymentReceipt::count());

        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->pending();
        $replacement = $this->start($invoice);
        $this->assertSame(0, $matches('follow_up'));
        $this->complete($replacement);
        $this->assertSame(0, $matches('outstanding'));
        $this->assertSame(0, $matches('follow_up'));
        $this->assertSame(1, $matches('failed'));
        $this->assertSame(1, $matches('succeeded'));
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), 'online')->count());
        $this->assertSame(0, PaymentReconciliation::filter(Transxn::query(), 'offline')->count());
        $this->assertSame(1, ShipmentPaymentReceipt::count());

        $admin = User::create(['name' => 'Admin', 'role' => User::ADMIN, 'verified' => true,
            'email' => 'finance@example.test', 'password' => bcrypt('test')]);
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        $this->actingAs($admin);
        $this->get(route('transxn.index', ['payment_channel' => 'online', 'reconciliation' => 'failed']))
            ->assertOk()->assertSee('Lipila history (2)')->assertSee($replacement->intent_id)
            ->assertSee($first->intent_id)->assertDontSee('260972827372');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET');

        ShipmentPaymentReceipt::query()->update(['amount' => 90]);
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), 'unverified')->count());
        $invoice->shipment->update(['client_id' => 999]);
        $this->assertSame(0, $matches('failed'));
        $this->assertTrue(PaymentReconciliation::history(collect([$invoice]))->isEmpty());
    }

    public function test_payment_reconciliation_handles_mixed_refunded_and_voided_receipts(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $intent = $this->start($invoice);
        $this->complete($intent);
        $channel = fn () => PaymentReconciliation::withChannel(Transxn::query()->select('transxns.id'))->first()->payment_channel;
        $extra = ShipmentPaymentReceipt::create(['shipment_id' => $invoice->shipment_id,
            'method_of_payment' => 'airtel', 'currency' => 'ZMW', 'amount' => 10, 'status' => 'active',
            'refunded' => false, 'receipt_number' => $invoice->receipt_number.'-2']);
        $this->assertSame('mixed', $channel());
        $extra->update(['receipt_number' => 'DIFFERENT']);
        $this->assertSame('unverified', $channel());
        $extra->update(['status' => 'voided_duplicate']);
        $this->assertSame('online', $channel());
        ShipmentPaymentReceipt::whereKey($intent->fresh()->receipt_id)->update(['refunded' => true]);
        $invoice->update(['status' => 'refunded']);
        $this->assertSame('online', $channel());
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), 'online', 'refund')->count());
        $invoice->update(['status' => 'voided_duplicate']);
        $this->assertSame('none', $channel());
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), null, 'duplicate')->count());
    }

    public function test_payment_reconciliation_excludes_replaced_invoices_from_follow_up(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $this->complete($this->start($invoice), ['status' => 'Failed']);
        $new = Transxn::create(['shipment_id' => $invoice->shipment_id, 'receipt_number' => 'REVISED',
            'total' => 120, 'currency' => 'ZMW', 'status' => 'pending']);
        $this->assertSame([$new->id], PaymentReconciliation::filter(Transxn::query(), null, 'outstanding')->pluck('id')->all());
        $this->assertSame(0, PaymentReconciliation::filter(Transxn::query(), null, 'follow_up')->count());
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), null, 'failed')->count());
    }

    public function test_payment_reconciliation_keeps_cash_separate_from_a_late_online_success(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $intent = $this->start($invoice);
        $intent->update(['cash_override_at' => now()]);
        ShipmentPaymentReceipt::create(['shipment_id' => $invoice->shipment_id, 'amount' => 100,
            'receipt_number' => $invoice->receipt_number.'-1', 'status' => 'active', 'refunded' => false,
            'currency' => 'ZMW', 'method_of_payment' => 'cash_payment']);
        $invoice->update(['status' => 'completed']);
        $this->complete($intent);
        $this->assertSame(1, PaymentReconciliation::filter(Transxn::query(), 'offline', 'review')->count());
        $this->assertSame(0, PaymentReconciliation::filter(Transxn::query(), 'online')->count());
        $this->assertSame(1, ShipmentPaymentReceipt::count());
    }

    public function test_confirmed_failure_allows_a_new_attempt_but_does_not_create_receipts(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->complete($intent, ['status' => 'Failed']);
        $this->assertSame('failed', $intent->fresh()->status);
        Http::swap(new \Illuminate\Http\Client\Factory()); $this->pending();
        $next = $this->start($invoice);
        $this->assertNotSame($intent->intent_id, $next->intent_id);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
    }

    public function test_wrong_currency_and_unrelated_reference_cannot_settle(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->complete($intent, ['referenceId' => 'another-reference']);
        $this->assertSame('processing', $intent->fresh()->status);
        $this->complete($intent, ['currency' => 'USD']);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_disabled_provider_does_not_start_a_collection(): void
    {
        $invoice = $this->invoice(); Http::fake(); config(['lipila.enabled' => false]);
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class)
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money', 'phone' => '0972827372'])
            ->assertStatus(503)->assertJsonPath('error.code', 'PAYMENTS_UNAVAILABLE');
        Http::assertNothingSent();
    }

    public function test_api_normalizes_phone_and_resumes_existing_intent(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class)
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money', 'phone' => '0972827372'])
            ->assertCreated()->assertJsonPath('data.provider', 'lipila');
        $this->getJson('/api/v1/payments/invoices/' . $invoice->id . '/intent')->assertOk()->assertJsonPath('data.status', 'processing');
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['accountNumber'] === '260972827372');
    }

    public function test_invoice_request_keys_resolve_only_the_original_owned_collection(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $first = (string) \Illuminate\Support\Str::uuid();
        $alias = (string) \Illuminate\Support\Str::uuid();
        $input = ['method'=>'mobile-money', 'phone'=>'0972827372', 'invoiceId'=>$invoice->id];
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class);
        $post = '/api/v1/payments/intents';
        $this->postJson($post, $input + ['idempotencyKey'=>$alias], ['Idempotency-Key'=>$first])->assertStatus(422);
        foreach ([$first, $alias, $alias] as $key) {
            $this->postJson($post, $input + ['idempotencyKey'=>$key], ['Idempotency-Key'=>$key])->assertCreated();
        }
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === "POST"));
        $intent = PortalPaymentIntent::sole();
        $url = "/api/v1/payments/invoices/{$invoice->id}/requests/";
        config(['lipila.secret_key'=>'']);
        foreach ([$first, $alias] as $key) {
            $this->getJson($url.$key)->assertOk()->assertJsonPath('data.id', $intent->intent_id);
        }
        $this->getJson($url.\Illuminate\Support\Str::uuid())->assertOk()->assertJsonPath('data', null);
        $this->getJson($url.'bad')->assertStatus(422);
        $this->getJson('/api/v1/payments/invoices/99999/requests/'.$alias)->assertNotFound();
        $intent->update(['client_id'=>9999]);
        $this->getJson($url.$alias)->assertStatus(422);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === "POST"));
    }

    public function test_another_customer_cannot_read_the_payment(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $intent->update(['client_id' => 9999]);
        $this->getJson('/api/v1/payments/intents/' . $intent->intent_id)->assertNotFound();
    }

    public function test_same_key_replays_failure_without_charging_again_and_rejects_changed_details(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $input = ['method' => 'mobile-money', 'phone' => '260970000001', 'idempotencyKey' => (string) \Illuminate\Support\Str::uuid()];
        $service = app(LipilaPayments::class);
        $intent = $service->create($invoice, $invoice->shipment->client_id, $input);
        $this->complete($intent, ['status' => 'Failed']);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::fake();
        $this->assertSame($intent->id, $service->create($invoice, $invoice->shipment->client_id, $input)->id);
        try { $service->create($invoice, $invoice->shipment->client_id, array_replace($input, ['phone' => '260970000002'])); $this->fail('Changed details must be rejected.'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('idempotencyKey', $e->errors()); }
        Http::assertNothingSent();
    }

    public function test_legacy_payment_request_bindings_survive_upgrade_and_conflicts_stop_migration(): void
    {
        $invoice = $this->invoice();
        $this->pending();
        $intent = $this->start($invoice);
        $legacy = 'portal_payment_request_aliases';
        if (!\Illuminate\Support\Facades\Schema::hasTable($legacy)) {
            \Illuminate\Support\Facades\Schema::create($legacy, function ($table) {
                $table->unsignedBigInteger('client_id');
                $table->uuid('request_key');
                $table->unsignedBigInteger('payment_intent_id');
                $table->char('request_fingerprint', 64);
                $table->timestamp('created_at');
            });
        }
        $key = (string) \Illuminate\Support\Str::uuid();
        $binding = ['client_id'=>$intent->client_id, 'request_key'=>$key,
            'payment_intent_id'=>$intent->id, 'request_fingerprint'=>str_repeat('a',64)];
        \Illuminate\Support\Facades\DB::table($legacy)->insert($binding + ['created_at'=>now()]);
        $migration = require database_path('migrations/2026_12_31_000014_reconcile_payment_request_aliases.php');
        $migration->up();
        $migration->up();
        $this->assertDatabaseCount('customer_portal_payment_request_aliases',1);
        $this->assertDatabaseHas('customer_portal_payment_request_aliases',$binding + ['invoice_id'=>$invoice->id]);
        $this->getJson("/api/v1/payments/invoices/{$invoice->id}/requests/$key")
            ->assertOk()->assertJsonPath('data.id',$intent->intent_id);
        \Illuminate\Support\Facades\DB::table($legacy)->where('request_key',$key)
            ->update(['request_fingerprint'=>str_repeat('b',64)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment request history requires reconciliation.');
        $migration->up();
    }

    public function test_request_recovery_uses_exact_key_not_the_latest_failed_or_pending_intent(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $service = app(LipilaPayments::class);
        $client = (int) $invoice->shipment->client_id;
        $firstKey = (string) \Illuminate\Support\Str::uuid();
        $secondKey = (string) \Illuminate\Support\Str::uuid();
        $input = ['method' => 'mobile-money', 'phone' => '260970000001', 'idempotencyKey' => $firstKey];
        $first = $service->create($invoice, $client, $input);
        $this->complete($first, ['status' => 'Failed']);
        Http::swap(new \Illuminate\Http\Client\Factory()); $this->pending();
        $second = $service->create($invoice, $client, array_replace($input, ['idempotencyKey' => $secondKey]));
        $url = '/api/v1/payments/invoices/' . $invoice->id . '/requests/';
        $this->getJson($url . $firstKey)->assertOk()->assertJsonPath('data.id', $first->intent_id)->assertJsonPath('data.status', 'failed');
        $this->getJson($url . $secondKey)->assertOk()->assertJsonPath('data.id', $second->intent_id);
        $this->getJson($url . (string) \Illuminate\Support\Str::uuid())->assertOk()->assertJsonPath('data', null);
        $this->getJson($url . 'not-a-uuid')->assertStatus(422);
        $otherBill = Transxn::create(['shipment_id' => $invoice->shipment_id, 'receipt_number' => 'REC-OTHER-KEY', 'total' => 100, 'currency' => 'ZMW', 'status' => 'pending']);
        $this->getJson('/api/v1/payments/invoices/' . $otherBill->id . '/requests/' . $firstKey)->assertOk()->assertJsonPath('data', null);
        $other = User::create(['name' => 'Other', 'email' => 'other-request-key@example.test', 'password' => bcrypt('test'), 'role' => 4, 'verified' => true]);
        Client::create(['user_id' => $other->id, 'code' => 2, 'name' => 'Other', 'email' => $other->email, 'responsible_mobile' => '000']);
        $this->actingAs($other, 'web')->getJson($url . $firstKey)->assertNotFound();
        $this->actingAs($other, 'web')->getJson($url . (string) \Illuminate\Support\Str::uuid())->assertNotFound();
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_deduplicated_request_key_remains_bound_after_original_failure(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $service = app(LipilaPayments::class);
        $client = (int) $invoice->shipment->client_id;
        $firstKey = (string) \Illuminate\Support\Str::uuid();
        $aliasKey = (string) \Illuminate\Support\Str::uuid();
        $input = ['method' => 'mobile-money', 'phone' => '260970000001', 'idempotencyKey' => $firstKey];
        $first = $service->create($invoice, $client, $input);
        $aliasInput = array_replace($input, ['idempotencyKey' => $aliasKey]);
        $this->assertSame($first->id, $service->create($invoice, $client, $aliasInput)->id);
        $this->assertDatabaseCount('customer_portal_payment_intents', 1);
        $this->assertDatabaseHas('customer_portal_payment_request_aliases', ['client_id' => $client, 'request_key' => $aliasKey, 'payment_intent_id' => $first->id]);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
        $this->complete($first, ['status' => 'Failed']);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::fake();
        $this->getJson('/api/v1/payments/invoices/' . $invoice->id . '/requests/' . $aliasKey)
            ->assertOk()->assertJsonPath('data.id', $first->intent_id)->assertJsonPath('data.status', 'failed');
        $this->assertSame($first->id, $service->create($invoice, $client, $aliasInput)->id);
        try { $service->create($invoice, $client, array_replace($aliasInput, ['phone' => '260970000002'])); $this->fail('Changed alias details must be rejected.'); }
        catch (\Illuminate\Validation\ValidationException $e) { $this->assertArrayHasKey('idempotencyKey', $e->errors()); }
        $this->assertDatabaseCount('customer_portal_payment_intents', 1);
        Http::assertNothingSent();
    }

    public function test_superseding_invoice_cannot_bypass_a_pending_attempt(): void
    {
        $invoice = $this->invoice(); $this->pending(); $this->start($invoice);
        $other = Transxn::create(['shipment_id' => $invoice->shipment_id, 'receipt_number' => 'REC-NEW', 'total' => 100, 'currency' => 'ZMW', 'status' => 'pending']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->start($other);
    }

    public function test_cashier_guard_blocks_unresolved_attempt(): void
    {
        $invoice = $this->invoice(); $this->pending(); $this->start($invoice);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\Modules\CustomerPortalApi\Services\PaymentAttemptGuard::class)->assertNoUnresolvedPayment($invoice->shipment_id);
    }

    public function test_reconciliation_continues_when_new_collections_are_disabled(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        config(['lipila.enabled' => false]); $this->complete($intent);
        $this->assertSame('succeeded', $intent->fresh()->status);
        $this->assertSame('completed', $invoice->fresh()->status);
    }

    public function test_new_owner_cannot_resume_old_owners_checkout(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $invoice->shipment->update(['client_id' => 999]);
        $this->getJson('/api/v1/payments/intents/' . $intent->intent_id)->assertNotFound();
        $this->complete($intent);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
    }

    public function test_late_success_after_failure_requires_review_without_settlement(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->complete($intent, ['status' => 'Failed']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['referenceId' => $intent->intent_id, 'status' => 'Successful', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100])]);
        app(LipilaPayments::class)->refresh($intent->fresh(), true);
        $this->assertSame('review', $intent->fresh()->status);
        $this->assertNotNull($intent->fresh()->review_reason);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
    }

    public function test_callback_replay_records_one_event_and_one_receipt(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response(['referenceId' => $intent->intent_id, 'status' => 'Successful', 'type' => 'Collection', 'currency' => 'ZMW', 'amount' => 100])]);
        $this->signedCallback(['referenceId' => $intent->intent_id])->assertOk();
        $this->signedCallback(['referenceId' => $intent->intent_id])->assertOk();
        $this->signedCallback(['referenceId' => $intent->intent_id, 'changed' => true])->assertStatus(409);
        $this->assertSame(1, ShipmentPaymentReceipt::count());
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('payment_webhook_events')->count());
        Http::assertSentCount(1);
    }

    public function test_callback_503_is_retryable_and_does_not_acknowledge_unverified_success(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->signedCallback(['referenceId' => $intent->intent_id, 'status' => 'Successful'])->assertStatus(503);
        $this->assertNull(\Illuminate\Support\Facades\DB::table('payment_webhook_events')->value('processed_at'));
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    private function signedCallback(array $data)
    {
        $body = json_encode($data); $timestamp = (string) time();
        $sig = 'v1,' . base64_encode(hash_hmac('sha256', 'test-event.' . $timestamp . '.' . $body, str_repeat('x', 32), true));
        return $this->call('POST', '/api/v1/payments/lipila/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_WEBHOOK_ID' => 'test-event', 'HTTP_WEBHOOK_TIMESTAMP' => $timestamp, 'HTTP_WEBHOOK_SIGNATURE' => $sig,
        ], $body);
    }

    /** @dataProvider invalidAmounts */
    public function test_money_parser_rejects_ambiguous_values($value): void
    {
        $this->assertNull(\Modules\CustomerPortalApi\Services\PaymentAttemptGuard::minorUnits($value));
    }

    public static function invalidAmounts(): array
    {
        return [[-1], ['1e2'], ['100.001'], [100.001], ['100,00'], [' 100'], [null], [true], [[]], ['NaN'], ['Infinity'], ['99999999999999999']];
    }

    public function test_extra_precision_provider_amount_does_not_round_into_success(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->complete($intent, ['amount' => 100.001]);
        $this->assertSame('review', $intent->fresh()->status);
    }

    public function test_non_object_provider_response_leaves_attempt_unresolved(): void
    {
        $invoice = $this->invoice(); Http::fake(['*' => Http::response('"Successful"', 200)]);
        $intent = $this->start($invoice);
        $this->assertSame('processing', $intent->status);
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_changing_environment_does_not_query_the_wrong_wallet(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        Http::swap(new \Illuminate\Http\Client\Factory()); Http::fake();
        config(['lipila.base_url' => 'https://api.lipila.dev']);
        $intent->update(['provider_environment' => 'https://api.lipila.io']);
        app(LipilaPayments::class)->refresh($intent);
        Http::assertNothingSent();
    }

    public function test_foreign_currency_receipts_block_new_collection_until_reviewed(): void
    {
        $invoice = $this->invoice(); $this->pending();
        ShipmentPaymentReceipt::create(['shipment_id' => $invoice->shipment_id, 'amount' => 10, 'currency' => 'USD', 'status' => 'active', 'refunded' => false, 'method_of_payment' => 'cash']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->start($invoice);
    }

    public function test_unconfigured_bridge_cannot_claim_payment_success(): void
    {
        $invoice = $this->invoice(); Http::fake(); config(['customerportalapi.payment_provider' => 'arbitrary-bridge']);
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class)
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money'])->assertStatus(503);
        Http::assertNothingSent();
    }

    public function test_cashier_endpoint_refuses_payment_during_online_attempt(): void
    {
        $invoice = $this->invoice(); $this->pending(); $this->start($invoice);
        $this->mock(\Modules\Cargo\Services\ShipmentOperationAccessService::class, function ($mock) {
            $mock->shouldReceive('canOperate')->once()->andReturn(true);
        });
        $request = Request::create('/', 'POST', ['shipment_id' => $invoice->shipment_id, 'final_total' => 100,
            'method_of_payment' => ['cash'], 'payment_amount' => [100]]);
        $response = app(\Modules\Cargo\Http\Controllers\ShipmentController::class)->markAsPaid($request, app(\App\Services\AuditLogService::class));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('ONLINE_PAYMENT_PENDING', $response->getData(true)['error']);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
        $this->assertSame(0, \Illuminate\Support\Facades\DB::transactionLevel());
    }

    public function test_audit_failure_rolls_back_receipt_invoice_and_shipment_together(): void
    {
        $invoice = $this->invoice(); $this->pending(); $intent = $this->start($invoice);
        $this->mock(\App\Services\AuditLogService::class, function ($mock) {
            $mock->shouldReceive('createLog')->andThrow(new \RuntimeException('Simulated audit outage'));
        });
        try { $this->complete($intent); $this->fail('Expected audit exception.'); }
        catch (\RuntimeException $e) { $this->assertSame('Simulated audit outage', $e->getMessage()); }
        $this->assertSame('pending', $invoice->fresh()->status);
        $this->assertSame('processing', $intent->fresh()->status);
        $this->assertSame(0, ShipmentPaymentReceipt::count());
        $this->assertEquals(0, $invoice->shipment->fresh()->paid);
    }

    public function test_client_amount_currency_and_success_flags_are_ignored(): void
    {
        $invoice = $this->invoice(); $this->pending();
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class)
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money', 'phone' => '0970000001',
                'amountMinor' => 1, 'currency' => 'USD', 'status' => 'succeeded', 'paid' => true])
            ->assertCreated()->assertJsonPath('data.amount.amountMinor', 10000)->assertJsonPath('data.amount.currency', 'ZMW')
            ->assertJsonPath('data.status', 'processing');
        $this->assertSame('pending', $invoice->fresh()->status);
    }

    public function test_array_phone_payload_returns_validation_error_without_charge(): void
    {
        $invoice = $this->invoice(); Http::fake();
        $this->withoutMiddleware(\Modules\CustomerPortalApi\Http\Middleware\PortalCsrfMiddleware::class)
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money', 'phone' => ['0970000001']])->assertStatus(422);
        Http::assertNothingSent();
    }
}
