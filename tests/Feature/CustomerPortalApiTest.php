<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Transxn;
use App\Mail\OTPMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Country;
use Modules\Cargo\Entities\Package;
use Modules\Cargo\Entities\Shipment;
use Modules\Cargo\Entities\OnlineBookingRequest;
use Modules\Cargo\Services\OnlineBookingService;
use Modules\Cargo\Entities\ShipmentSetting;
use Modules\Cargo\Entities\State;
use Modules\Cargo\Services\MobilePricingSettings;
use Modules\CustomerPortalApi\Models\PortalPaymentIntent;
use Tests\TestCase;

class CustomerPortalApiTest extends TestCase
{
    use RefreshDatabase;

    /** @dataProvider supplierOnlineMethods */
    public function test_supplier_online_payments_use_the_quote_and_convert_after_signed_confirmation(string $preference, string $method, bool $amountMatches, bool $staffPrompt = false)
    {
        [$customer, $client] = $this->createCustomer('fund-supplier@example.test');
        [$other] = $this->createCustomer('other-funding-customer@example.test');
        $branch = Branch::create(['name' => 'FCP payment branch', 'code' => 22, 'email' => 'fund-branch@example.test', 'user_id' => $customer->id, 'is_archived' => 0]);
        config(['fcp.unassigned_branch_id' => $branch->id, 'lipila.enabled' => true, 'lipila.base_url' => 'https://api.lipila.dev',
            'lipila.secret_key' => 'fixture-key', 'lipila.webhook_secret' => base64_encode(str_repeat('p', 32))]);
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates' => json_encode(['ZMW' => '21.15', 'CNY' => '6.55'])]);
        $payload = [
            'submission_key' => (string) Str::uuid(), 'amount' => '120.00', 'currency' => 'ZMW', 'supplier_currency' => 'CNY',
            'route' => 'China', 'supplier_name' => 'Invoice Supplier', 'supplier_phone' => '+86 138 0013 8000',
            'supplier_email' => 'orders@invoice-supplier.example',
            'invoice_reference' => 'FUND-1', 'payment_method' => $preference,
        ];
        $url = '/api/v1/supplier-payment-requests';
        $this->actingAs($customer, 'web')->withSession(['_token' => 'supplier-csrf'])->withHeader('X-CSRF-Token', 'supplier-csrf');
        $reference = $this->postJson($url, $payload)->assertCreated()->json('data.reference');
        $quote = $this->getJson("$url/$reference")->assertOk()->assertJsonPath('data.paymentMethods.0', $method)
            ->assertJsonPath('data.quote.total', '122.40')->assertJsonPath('data.quote.receivingAmount', '37.16')->json('data.quote');
        $admin = User::create(['name' => 'Funding reviewer', 'email' => 'funding-reviewer@example.test', 'password' => Hash::make('password'), 'role' => User::ADMIN]);
        DB::table('currencies')->where('code', 'USD')->update(['default' => 1, 'status' => 1]);
        $this->actingAs($admin, 'web')->get('/fcp/customer-requests/'.substr($reference, 6))->assertOk()
            ->assertSee('Awaiting customer payment')->assertSee('Open customer payment page')->assertDontSee('Approve deposit');
        $path = "$url/$reference/payment";
        $input = ['method' => $method, 'phone' => '0970000000', 'idempotencyKey' => (string) Str::uuid(), 'quoteToken' => $quote['token'], 'amount' => 1];
        if ($method === 'card') {
            $input['billing'] = ['firstName' => 'Test', 'lastName' => 'Customer', 'email' => 'fund-supplier@example.test',
                'address' => 'Test street', 'city' => 'Lusaka', 'country' => 'ZM', 'zip' => '10101'];
        }
        $providerStatus = 'Pending';
        Http::fake(function ($request) use ($method, $amountMatches, &$providerStatus) {
            if ($request->method() === 'POST') {
                $order = $method === 'card' ? $request['collectionRequest'] : $request->data();
                $this->assertEquals(122.40, $order['amount']);
                $this->assertSame('ZMW', $order['currency']);
                $this->assertSame('260970000000', $order['accountNumber']);
                $this->assertStringEndsWith('/collections/'.$method, $request->url());
                return Http::response(['referenceId' => $order['referenceId'], 'identifier' => 'PROVIDER-FCP-1',
                    'cardRedirectionUrl' => $method === 'card' ? 'https://checkout.primenetpay.com/payment-checkout/test' : null]);
            }
            return Http::response(['referenceId' => $request['referenceId'], 'type' => 'Collection',
                'status' => $providerStatus, 'amount' => $amountMatches ? '122.4000' : '122.4100',
                'currency' => 'ZMW', 'identifier' => 'PROVIDER-FCP-1']);
        });

        $this->actingAs($other, 'web')->postJson($path, $input)->assertNotFound();
        $this->actingAs($customer, 'web')->postJson($path, array_replace($input, ['quoteToken' => str_repeat('f', 64)]))->assertUnprocessable();
        Http::assertNothingSent();
        if ($staffPrompt) {
            $staffPath = '/fcp/customer-requests/'.substr($reference, 6).'/mobile-money';
            $staffInput = array_replace($input, ['network' => 'airtel', 'idempotencyKey' => (string) Str::uuid()]);
            $this->postJson($staffPath, $staffInput)->assertForbidden();
            $this->getJson($staffPath)->assertForbidden();
            $staff = User::create(['name' => 'Other branch cashier', 'email' => 'other-cashier@example.test',
                'password' => Hash::make('password'), 'role' => User::STAFF]);
            Branch::create(['name' => 'Other FCP branch', 'code' => 23, 'email' => 'other-fcp-branch@example.test',
                'user_id' => $staff->id, 'is_archived' => 0]);
            $staff->givePermissionTo('view-fcp', 'confirm-paid-fcp');
            $this->actingAs($staff, 'web')->postJson($staffPath, $staffInput)->assertNotFound();
            $this->getJson($staffPath)->assertNotFound();
            $this->actingAs($admin, 'web')->getJson($staffPath)->assertOk()->assertJsonPath('canStart', true);
            $this->postJson($staffPath, array_replace($staffInput, ['phone' => '097']))->assertUnprocessable();
            $this->postJson($staffPath, array_replace($staffInput, ['quoteToken' => str_repeat('f', 64)]))->assertUnprocessable();
            Http::assertNothingSent();
            $this->postJson($staffPath, $staffInput)->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('canStart', false);
            $first = DB::table('fcp_payment_attempts')->first();
            $this->assertEquals($admin->id, $first->initiated_by);
            $this->postJson($staffPath, array_replace($staffInput, ['idempotencyKey' => (string) Str::uuid()]))
                ->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('canStart', false);
            Http::assertSentCount(1);
            $this->getJson($staffPath)->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('canStart', false);
            $this->assertDatabaseCount('fcp_transactions', 0);

            $providerStatus = 'Failed';
            DB::table('fcp_payment_attempts')->where('id', $first->id)->update(['last_checked_at' => now()->subMinute()]);
            $this->getJson($staffPath)->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('canStart', true);
            $providerStatus = 'Pending';
            $this->postJson($staffPath, array_replace($staffInput, ['idempotencyKey' => (string) Str::uuid()]))
                ->assertOk()->assertJsonPath('status', 'processing')->assertJsonPath('canStart', false);
            $this->assertDatabaseCount('fcp_payment_attempts', 2);
            $this->actingAs($customer, 'web');
        }
        $beforeWebhookCount = $staffPrompt ? 4 : 1;
        $intent = $this->postJson($path, $input)->assertOk()->assertJsonPath('data.status', $method === 'card' ? 'requires_action' : 'processing');
        if ($method === 'card') $intent->assertJsonPath('data.checkoutUrl', 'https://checkout.primenetpay.com/payment-checkout/test');
        $intentId = $intent->json('data.id');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.id', $intentId);
        $this->postJson($path, array_replace($input, ['idempotencyKey' => (string) Str::uuid()]))->assertOk()->assertJsonPath('data.id', $intentId);
        Http::assertSentCount($beforeWebhookCount);
        $this->assertDatabaseCount('fcp_transactions', 0);
        DB::table('fcp_settings')->where('id', 1)->update(['fee_bps' => 350, 'fx_rates' => json_encode(['ZMW' => '30', 'CNY' => '7'])]);
        $this->getJson("$url/$reference")->assertOk()->assertJsonPath('data.quote.token', $quote['token'])
            ->assertJsonPath('data.quote.receivingAmount', '37.16');

        $webhook = '/api/v1/payments/lipila/webhook';
        $this->postJson($webhook, ['referenceId' => $intentId])->assertUnauthorized();
        $providerStatus = 'Successful';
        $body = json_encode(['referenceId' => $intentId, 'amount' => 1], JSON_THROW_ON_ERROR);
        $eventId = 'fcp-payment-event';
        $timestamp = (string) time();
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', "$eventId.$timestamp.$body", str_repeat('p', 32), true));
        $notify = fn () => $this->call('POST', $webhook, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_WEBHOOK_ID' => $eventId,
            'HTTP_WEBHOOK_TIMESTAMP' => $timestamp, 'HTTP_WEBHOOK_SIGNATURE' => $signature,
        ], $body);
        $notify()->assertOk();
        $notify()->assertOk();
        if (!$amountMatches) {
            $this->assertDatabaseCount('fcp_transactions', 0);
            $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'review');
            $this->postJson($path, array_replace($input, ['idempotencyKey' => (string) Str::uuid()]))
                ->assertOk()->assertJsonPath('data.id', $intentId)->assertJsonPath('data.status', 'review');
            Http::assertSentCount(2);
            return;
        }
        $this->assertDatabaseCount('fcp_transactions', 1);
        $this->assertDatabaseHas('fcp_transactions', ['branch_id' => $branch->id, 'client_id' => $client->id,
            'funding_method' => $preference, 'status' => 'pending', 'total_funds' => 122.40, 'supplier_amount' => 37.16, 'funding_reference' => 'PROVIDER-FCP-1',
            'supplier_phone' => '+8613800138000', 'supplier_email' => 'orders@invoice-supplier.example']);
        $this->getJson($path)->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->getJson("$url/$reference")->assertOk()->assertJsonPath('data.fundingConfirmed', true)->assertJsonPath('data.status', 'pending_confirmation')
            ->assertJsonPath('data.supplierPhone', '+8613800138000');
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($path, $input)->assertOk()->assertJsonPath('data.status', 'succeeded');
        if ($staffPrompt) {
            $this->assertDatabaseHas('fcp_transactions', ['created_by' => $admin->id]);
            $this->actingAs($admin, 'web')->getJson($staffPath)->assertOk()->assertJsonPath('status', 'succeeded')
                ->assertJsonPath('canStart', false)->assertJsonPath('transactionUrl', '/fcp/1');
        }
        Http::assertSentCount($beforeWebhookCount + 1);
    }

    public static function supplierOnlineMethods(): array
    {
        return [
            'mobile money' => ['mobile_money', 'mobile-money', true],
            'card' => ['card', 'card', true],
            'mismatched amount requires review' => ['mobile_money', 'mobile-money', false],
            'staff mobile money prompt and retry' => ['mobile_money', 'mobile-money', true, true],
        ];
    }

    public function test_staff_can_approve_funded_manual_deposits_only_with_unique_proof()
    {
        Storage::fake('local');
        [$customer, $client] = $this->createCustomer('manual-funding@example.test');
        $admin = User::create(['name' => 'FCP approval admin', 'email' => 'approve-fcp@example.test', 'password' => Hash::make('password'), 'role' => User::ADMIN]);
        $branch = Branch::create(['name' => 'FCP deposit branch', 'code' => 21, 'email' => 'deposit-branch@example.test', 'user_id' => $admin->id, 'is_archived' => 0]);
        $client->update(['branch_id' => $branch->id]);
        DB::table('currencies')->where('code', 'USD')->update(['default' => 1, 'status' => 1]);
        $url = '/api/v1/supplier-payment-requests';
        $input = ['submission_key' => (string) Str::uuid(), 'amount' => '100.00', 'currency' => 'USD', 'supplier_currency' => 'AED',
            'route' => 'Dubai', 'supplier_name' => 'Manual Supplier', 'invoice_reference' => 'MANUAL-1', 'payment_method' => 'atm_deposit'];
        $this->actingAs($customer, 'web')->withSession(['_token' => 'supplier-csrf'])->withHeader('X-CSRF-Token', 'supplier-csrf');
        $first = $this->postJson($url, $input)->assertCreated()->json('data.reference');
        $quote = $this->getJson("$url/$first")->assertOk()->assertJsonPath('data.quote.total', '102.00')->json('data.quote.token');
        $adminPath = fn ($reference) => '/fcp/customer-requests/'.substr($reference, 6).'/approve-deposit';
        $approval = ['quote_token' => $quote, 'confirmed' => true, 'deposit_reference' => 'BANK-100'];
        $this->actingAs($admin, 'web')->postJson($adminPath($first), $approval)->assertUnprocessable();

        $proof = ['name' => 'bank-receipt.png', 'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+7kZ0AAAAASUVORK5CYII='];
        $this->actingAs($customer, 'web')->postJson("$url/$first/deposit-proof", ['quote_token' => $quote, 'deposit_proof' => $proof])->assertOk();
        $second = $this->postJson($url, array_replace($input, ['submission_key' => (string) Str::uuid(), 'payment_method' => 'office_cash', 'deposit_proof' => $proof]))
            ->assertCreated()->json('data.reference');
        $secondQuote = $this->getJson("$url/$second")->assertOk()->json('data.quote.token');
        DB::table('fcp_settings')->where('id', 1)->update(['fee_bps' => 350, 'fx_rates' => json_encode(['AED' => '4'])]);
        $this->getJson("$url/$first")->assertOk()->assertJsonPath('data.quote.token', $quote)
            ->assertJsonPath('data.quote.receivingAmount', '366.50');
        $this->postJson($adminPath($first), $approval)->assertForbidden();
        $this->actingAs($admin, 'web')->post($adminPath($first), $approval)->assertRedirect('/fcp/1');
        $this->post($adminPath($first), $approval)->assertRedirect('/fcp/1');
        $this->postJson($adminPath($second), array_replace($approval, ['quote_token' => $secondQuote, 'deposit_reference' => 'OFFICE-201']))
            ->assertUnprocessable();
        $this->assertDatabaseCount('fcp_transactions', 1);
        $this->assertDatabaseHas('fcp_transactions', ['client_id' => $client->id, 'funding_method' => 'atm_deposit',
            'total_funds' => 102, 'supplier_amount' => 366.50, 'status' => 'pending']);
    }

    public function test_supplier_payment_requests_are_customer_scoped_and_retry_safe()
    {
        $url = '/api/v1/supplier-payment-requests';
        $suppliersUrl = '/api/v1/supplier-payment-suppliers';
        $this->getJson($url)->assertUnauthorized();
        $this->getJson($suppliersUrl)->assertUnauthorized();
        [$customer, $client] = $this->createCustomer('supplier-customer@example.test');
        [$other] = $this->createCustomer('supplier-other@example.test');
        $body = [
            'submission_key' => (string) \Illuminate\Support\Str::uuid(),
            'amount' => '1250.50',
            'currency' => 'ZMW',
            'supplier_currency' => 'CNY',
            'route' => 'China',
            'supplier_name' => 'Supplier Example',
            'supplier_email' => 'orders@example.test',
            'invoice_reference' => 'CN-1001',
            'client_id' => 999999,
            'status' => 'paid',
        ];
        $post = fn ($input) => $this->actingAs($customer, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson($url, $input);

        $post(array_replace($body, ['amount' => '0']))->assertUnprocessable();
        $reference = $post($body)->assertCreated()->assertJsonPath('data.status', 'under_review')->json('data.reference');
        $post($body)->assertCreated()->assertJsonPath('data.reference', $reference);
        $post(array_merge($body, ['payment_method' => null]))->assertCreated()->assertJsonPath('data.reference', $reference);
        $post(array_merge($body, ['payment_method' => 'unsupported']))->assertUnprocessable();
        $newRequest = array_merge($body, [
            'submission_key' => (string) \Illuminate\Support\Str::uuid(),
            'payment_method' => 'mobile_money',
            'supplier_phone' => '+86 (138) 0013-8000',
        ]);
        $post(array_replace($newRequest, ['supplier_phone' => '13800138000']))->assertUnprocessable()
            ->assertJsonPath('error.fieldErrors.supplier_phone.0', 'Enter a valid supplier phone number with its country code.');
        // Historical requests keep a null preference and new requests retain the choice.
        $this->travel(1)->seconds();
        $newReference = $post($newRequest)->assertCreated()->assertJsonPath('data.paymentMethod', 'mobile_money')->json('data.reference');
        $post(array_replace($newRequest, ['supplier_phone' => '+8613800138000']))->assertCreated()
            ->assertJsonPath('data.reference', $newReference)->assertJsonPath('data.supplierPhone', '+8613800138000');
        $post(array_merge($newRequest, ['payment_method' => 'card']))->assertStatus(409);
        $post(array_replace($body, ['amount' => '500']))->assertStatus(409);
        $this->assertDatabaseCount('fcp_customer_requests', 2);
        $this->assertDatabaseCount('fcp_transactions', 0);
        $this->assertDatabaseHas('fcp_customer_requests', ['client_id' => $client->id, 'amount' => '1250.50']);
        $transfer = [
            'branch_id' => 1,
            'client_name' => 'Customer Example',
            'supplier_name' => 'Supplier Example',
            'route' => 'China',
            'currency' => 'ZMW',
            'supplier_currency' => 'CNY',
            'supplier_amount' => '250.00',
            'exchange_rate' => '0.25',
            'fx_snapshot' => '{}',
            'amount' => '1000.00',
            'fee_bps' => 200,
            'handling_fee' => '20.00',
            'total_funds' => '1020.00',
            'created_by' => 1,
            'created_at' => now()->addMinute(),
            'updated_at' => now(),
        ];
        $recordTransfer = fn ($clientId, $status) => \Illuminate\Support\Facades\DB::table('fcp_transactions')->insertGetId(array_merge($transfer, [
            'request_key' => (string) \Illuminate\Support\Str::uuid(),
            'client_id' => $clientId,
            'status' => $status,
        ]));
        $paid = $recordTransfer($client->id, 'paid');
        $pending = $recordTransfer($client->id, 'pending');
        $deleted = $recordTransfer($client->id, 'deleted');
        $recordTransfer(null, 'paid');

        $this->getJson($url)->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.reference', 'FCP-'.$pending)
            ->assertJsonPath('data.0.status', 'pending_confirmation')
            ->assertJsonPath('data.1.reference', 'FCP-'.$paid)
            ->assertJsonPath('data.1.status', 'paid')
            ->assertJsonPath('data.1.amount', '1020.00')
            ->assertJsonPath('data.2.reference', $newReference)
            ->assertJsonPath('data.2.paymentMethod', 'mobile_money')
            ->assertJsonPath('data.3.reference', $reference)
            ->assertJsonPath('data.3.receivingCurrency', 'CNY')
            ->assertJsonPath('data.3.paymentMethod', null);
        $savedSuppliers = $this->getJson($suppliersUrl)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Supplier Example')
            ->assertJsonPath('data.0.email', 'orders@example.test')
            ->assertJsonPath('data.0.phone', '+8613800138000');
        $this->assertSame(['id', 'name', 'email', 'phone'], array_keys($savedSuppliers->json('data.0')));
        $this->getJson($url.'/'.$newReference)->assertOk()
            ->assertJsonPath('data.invoiceReference', 'CN-1001')
            ->assertJsonPath('data.paymentMethod', 'mobile_money');
        $this->getJson($url.'/FCP-'.$paid)->assertOk()->assertJsonPath('data.status', 'paid');
        $this->getJson($url.'/FCP-'.$deleted)->assertNotFound();
        $this->actingAs($other, 'web')->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'/'.$newReference)->assertNotFound();
        $this->getJson($url.'/FCP-'.$paid)->assertNotFound();
        $this->getJson($suppliersUrl)->assertOk()->assertJsonCount(0, 'data');
        $this->get('/fcp/customer-requests')->assertForbidden();
        $requestDetails = '/fcp/customer-requests/'.substr($newReference, 6);
        $this->get($requestDetails)->assertForbidden();

        $admin = User::create(['name' => 'FCP reviewer', 'email' => 'supplier-admin@example.test', 'password' => Hash::make('password'), 'role' => User::ADMIN]);
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1, 'status' => 1]);
        $this->actingAs($admin, 'web')->get('/fcp/customer-requests')->assertOk()
            ->assertSee($reference)->assertSee('Supplier Example')->assertSee('CN-1001')->assertSee('Mobile money');
        $this->get('/fcp/customer-requests?q=CN-1001&method=mobile_money')->assertOk()
            ->assertSee($newReference)->assertDontSee($reference);
        $this->get('/fcp/customer-requests?q='.$reference)->assertOk()
            ->assertSee($reference)->assertDontSee($newReference);
        $this->get($requestDetails)->assertOk()->assertSee($newReference)->assertSee('CN-1001')->assertSee('Mobile money');
        $this->get('/fcp/customer-requests/999999')->assertNotFound();

        $staff = User::create(['name' => 'Branch reviewer', 'email' => 'branch-reviewer@example.test', 'password' => Hash::make('password'), 'role' => User::STAFF]);
        $staff->givePermissionTo('view-fcp');
        $this->actingAs($staff, 'web')->get('/fcp/customer-requests')->assertOk()->assertDontSee($newReference);
        $this->get($requestDetails)->assertNotFound();
    }

    public function test_manual_supplier_deposit_receipts_are_private_and_retry_safe()
    {
        $disk = Storage::fake('local');
        $url = '/api/v1/supplier-payment-requests';
        [$customer, $client] = $this->createCustomer('deposit-customer@example.test');
        [$other] = $this->createCustomer('deposit-other@example.test');
        $receipt = [
            'name' => 'bank-receipt.png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9kAAAAASUVORK5CYII=',
        ];
        $body = [
            'submission_key' => (string) \Illuminate\Support\Str::uuid(),
            'supplier_name' => 'Supplier Example',
            'invoice_reference' => 'INV-1',
            'currency' => 'ZMW',
            'supplier_currency' => 'CNY',
            'route' => 'China',
            'amount' => '300.00',
            'payment_method' => 'atm_deposit',
        ];
        $post = fn ($actor, $path, $data) => $this->actingAs($actor, 'web')
            ->withSession(['_token' => 'receipt-csrf-token'])
            ->withHeader('X-CSRF-Token', 'receipt-csrf-token')
            ->postJson($path, $data);

        $post($customer, $url, $body + ['deposit_proof' => ['name' => 'invalid.png', 'data' => base64_encode('not a receipt')]])
            ->assertUnprocessable();
        $post($customer, $url, array_replace($body, ['payment_method' => 'card', 'deposit_proof' => $receipt]))
            ->assertUnprocessable();
        $payload = $body + ['deposit_proof' => $receipt];
        $reference = $post($customer, $url, $payload)->assertCreated()
            ->assertJsonPath('data.depositProofName', 'bank-receipt.png')
            ->assertJsonPath('data.status', 'under_review')->json('data.reference');
        $post($customer, $url, $payload)->assertCreated()->assertJsonPath('data.reference', $reference);
        $post($customer, $url, array_replace($payload, ['deposit_proof' => array_replace($receipt, ['name' => 'replacement.png'])]))
            ->assertStatus(409);

        $lateReference = $post($customer, $url, array_replace($body, [
            'submission_key' => (string) \Illuminate\Support\Str::uuid(),
            'payment_method' => 'office_cash',
        ]))->assertCreated()->json('data.reference');
        $lateUrl = $url.'/'.$lateReference.'/deposit-proof';
        $post($other, $lateUrl, ['deposit_proof' => $receipt])->assertNotFound();
        $post($customer, $lateUrl, ['deposit_proof' => $receipt])->assertOk()
            ->assertJsonPath('data.depositProofName', 'bank-receipt.png');
        $post($customer, $lateUrl, ['deposit_proof' => $receipt])->assertOk();
        $post($customer, $lateUrl, ['deposit_proof' => array_replace($receipt, ['name' => 'replacement.png'])])->assertStatus(409);
        $details = $this->getJson($url.'/'.$lateReference)->assertOk()
            ->assertJsonPath('data.depositProofName', 'bank-receipt.png')
            ->assertJsonPath('data.status', 'under_review');
        $this->assertArrayNotHasKey('deposit_proof_path', $details->json('data'));
        $this->assertDatabaseCount('fcp_customer_requests', 2);
        $this->assertDatabaseCount('fcp_transactions', 0);
        $this->assertCount(2, $disk->allFiles('fcp/deposit-proofs/'.$client->id));

        $id = substr($reference, 6);
        $download = '/fcp/customer-requests/'.$id.'/deposit-proof';
        $this->get($download)->assertForbidden();
        $admin = User::create(['name' => 'Deposit reviewer', 'email' => 'deposit-admin@example.test', 'password' => Hash::make('password'), 'role' => User::ADMIN]);
        $response = $this->actingAs($admin, 'web')->get($download)->assertOk()
            ->assertDownload('deposit-proof-'.$reference.'.png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(base64_decode($receipt['data']), $response->streamedContent());
        \Illuminate\Support\Facades\DB::table('currencies')->where('code', 'USD')->update(['default' => 1, 'status' => 1]);
        $this->get('/fcp/customer-requests?receipt=attached')->assertOk()->assertSee($reference)->assertSee('Attached');
        $this->get('/fcp/customer-requests/'.$id)->assertOk()->assertSee($download)->assertSee('bank-receipt.png');
    }

    public function test_mobile_telemetry_accepts_allowlisted_redacted_events()
    {
        $this->postJson('/api/v1/telemetry/events', [
            'event' => 'app_opened',
            'appVersion' => '1.0.0',
            'platform' => 'android',
            'properties' => ['screen' => 'home'],
        ])->assertStatus(202);
    }

    public function test_mobile_telemetry_rejects_sensitive_property_names()
    {
        $this->postJson('/api/v1/telemetry/events', [
            'event' => 'api_error_occurred',
            'properties' => ['email' => 'customer@example.test'],
        ])->assertStatus(422)->assertJsonPath('error.code', 'SENSITIVE_TELEMETRY_REJECTED');
    }

    public function test_local_uat_payment_settles_once_and_reuses_the_intent()
    {
        list($user, $client) = $this->createCustomer('payment@example.test');
        $shipment = $this->createShipment($client, 'PAYMENT-123');
        $invoice = Transxn::create([
            'shipment_id' => $shipment->id,
            'receipt_number' => 'INV-UAT-1',
            'total' => 125,
            'currency' => 'ZMW',
            'status' => 'pending',
        ]);
        config(['customerportalapi.payment_provider' => 'local-uat']);

        $this->actingAs($user, 'web')->getJson('/api/v1/invoices/' . $invoice->id . '/document')
            ->assertOk()
            ->assertJsonPath('data.filename', 'new-worldcargo-invoice-inv-uat-1.html')
            ->assertJsonPath('data.mimeType', 'text/html;charset=utf-8');

        $request = fn () => $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/payments/intents', ['invoiceId' => $invoice->id, 'method' => 'mobile-money']);

        $first = $request();
        $first->assertCreated()->assertJsonPath('data.status', 'succeeded');
        $this->actingAs($user, 'web')->getJson('/api/v1/invoices/' . $invoice->id)
            ->assertOk()->assertJsonPath('data.total.currency', 'ZMW');
        $request()->assertStatus(422)->assertJsonPath('error.code', 'INVOICE_NOT_PAYABLE');
        $this->assertSame('completed', $invoice->fresh()->status);
        $this->assertSame(1, PortalPaymentIntent::where('invoice_id', $invoice->id)->count());
        $this->actingAs($user, 'web')->getJson('/api/v1/invoices/' . $invoice->id . '/receipt-document')
            ->assertOk()
            ->assertJsonPath('data.filename', 'new-worldcargo-receipt-inv-uat-1.html');
    }

    public function test_google_sign_in_verifies_nonce_and_creates_the_existing_customer_session()
    {
        $clientId = 'portal-test.apps.googleusercontent.com';
        config(['customerportalapi.google_web_client_id' => $clientId]);
        [$user] = $this->createCustomer('google-portal-test@gmail.com');
        $user->update(['verified' => false]);
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        $publicKey = openssl_pkey_get_details($key)['key'];
        \Illuminate\Support\Facades\Http::fake([
            'https://www.googleapis.com/oauth2/v1/certs' => \Illuminate\Support\Facades\Http::response(['test-key' => $publicKey]),
        ]);
        $url = '/api/v1/auth/google';
        $challenge = $this->getJson($url)->assertOk();
        $nonce = $challenge->json('data.nonce');
        $csrf = $challenge->headers->get('X-CSRF-Token');
        $credential = fn ($overrides = []) => \Firebase\JWT\JWT::encode(array_replace([
            'iss' => 'https://accounts.google.com', 'aud' => $clientId,
            'iat' => time() - 2, 'exp' => time() + 600, 'nonce' => $nonce,
            'sub' => 'google-test-subject', 'email' => $user->email, 'email_verified' => true,
        ], $overrides), $privateKey, 'RS256', 'test-key');

        $this->postJson($url, ['credential' => $credential()])->assertStatus(419);
        $this->withHeader('X-CSRF-Token', $csrf);
        $this->postJson($url, ['credential' => $credential(['aud' => 'other-client'])])->assertUnauthorized();
        $this->postJson($url, ['credential' => $credential(['nonce' => 'other-browser'])])->assertUnauthorized();
        $valid = $credential();
        $this->postJson($url, ['credential' => $valid])->assertOk()
            ->assertJsonPath('data.id', (string) $user->id)
            ->assertJsonPath('data.provider', 'google')
            ->assertJsonPath('data.verified', true);
        $this->getJson('/api/v1/session')->assertOk()->assertJsonPath('data.verified', true);
        $this->getJson('/api/v1/shipments')->assertOk();
        $this->assertSame('google-test-subject', $user->fresh()->provider_id);
        $this->assertFalse((bool) $user->fresh()->verified);
        $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.verified', false);
        $this->getJson('/api/v1/shipments')->assertForbidden()->assertJsonPath('error.code', 'CONTACT_UNVERIFIED');
        $challenge = $this->getJson($url)->assertOk();
        $this->withHeader('X-CSRF-Token', $challenge->headers->get('X-CSRF-Token'))
            ->postJson($url, ['credential' => $valid])->assertUnauthorized();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_customer_can_login_and_receive_the_portal_user_contract()
    {
        list($user) = $this->createCustomer('one@example.test');

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.id', (string) $user->id)
            ->assertJsonPath('data.email', $user->email)
            ->assertHeader('X-Request-ID');
        $this->assertArrayNotHasKey('remember_token', $response->json('data'));
    }

    public function test_customer_can_reset_password_with_a_single_use_otp()
    {
        Mail::fake();
        list($user) = $this->createCustomer('otp-reset@example.test');

        $this->postJson('/api/v1/auth/password/forgot', [
            'identifier' => $user->email,
        ])->assertOk();

        $code = (string) Mail::sent(\App\Mail\OTPMail::class)->last()->otp;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $payload = [
            'identifier' => $user->email,
            'code' => $code,
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ];
        $this->postJson('/api/v1/auth/password/reset', $payload)->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('new-password-123', $user->password));
        $this->assertNull($user->otp);
        $this->assertNull($user->otp_expires_at);
        $this->postJson('/api/v1/auth/password/reset', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'OTP_INVALID');
    }

    public function test_otp_email_renders_for_logged_out_password_recovery()
    {
        $html = (new OTPMail('482913', 'George Munganga'))->render();

        $this->assertStringContainsString('Hello George Munganga,', $html);
        $this->assertStringContainsString('482913', $html);
    }

    public function test_native_mobile_session_can_read_write_and_logout_without_browser_cookies()
    {
        list($user) = $this->createCustomer('native@example.test');

        $login = $this->withHeader('X-NWC-Mobile-Client', '1')->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ]);

        $login->assertOk()
            ->assertJsonStructure(['meta' => ['mobileSession' => ['token', 'csrfToken', 'expiresAt']]]);
        $token = $login->json('meta.mobileSession.token');
        $csrf = $login->json('meta.mobileSession.csrfToken');
        $headers = ['X-NWC-Mobile-Client' => '1', 'Authorization' => 'Bearer ' . $token];

        $this->withHeaders($headers)->getJson('/api/v1/profile')
            ->assertOk()->assertJsonPath('data.email', $user->email);
        $this->withHeaders($headers)->patchJson('/api/v1/profile', ['firstName' => 'Native'])
            ->assertStatus(419)->assertJsonPath('error.code', 'CSRF_TOKEN_MISMATCH');
        $this->withHeaders($headers + ['X-CSRF-Token' => $csrf])
            ->patchJson('/api/v1/profile', ['firstName' => 'Native'])
            ->assertOk()->assertJsonPath('data.firstName', 'Native');
        $this->withHeaders($headers + ['X-CSRF-Token' => $csrf])
            ->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->withHeaders($headers)->getJson('/api/v1/profile')
            ->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_native_mobile_can_upload_and_apply_a_profile_photo()
    {
        Storage::fake(config('filesystems.portal_disk', config('filesystems.default', 'local')));
        list($user) = $this->createCustomer('native-upload@example.test');
        $login = $this->withHeader('X-NWC-Mobile-Client', '1')->postJson('/api/v1/auth/login', [
            'identifier' => $user->email,
            'password' => 'password',
        ]);
        $token = $login->json('meta.mobileSession.token');
        $csrf = $login->json('meta.mobileSession.csrfToken');
        $headers = ['X-NWC-Mobile-Client' => '1', 'Authorization' => 'Bearer ' . $token, 'X-CSRF-Token' => $csrf];

        $photo = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        $intent = $this->withHeaders($headers)->postJson('/api/v1/files/upload-intents', [
            'fileName' => 'avatar.png',
            'contentType' => 'image/png',
            'sizeBytes' => strlen($photo),
            'purpose' => 'profile-photo',
        ]);
        $intent->assertCreated()->assertJsonPath('data.requiresPortalAuth', true);
        $fileId = $intent->json('data.fileId');

        $this->call('PUT', '/api/v1/files/' . $fileId . '/content', [], [], [], [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'HTTP_X_NWC_MOBILE_CLIENT' => '1',
            'HTTP_X_CSRF_TOKEN' => $csrf,
            'CONTENT_TYPE' => 'image/png',
        ], $photo)->assertNoContent();
        $this->withHeaders($headers)->postJson('/api/v1/files/' . $fileId . '/complete')
            ->assertStatus(202)->assertJsonPath('data.fileId', $fileId);
        $profile = $this->withHeaders($headers)->patchJson('/api/v1/profile', ['avatarFileId' => $fileId]);
        $profile->assertOk();
        $path = '/api/v1/files/' . $fileId . '/download';
        $this->assertStringEndsWith($path, $profile->json('data.avatar'));
        $this->withHeaders($headers)->getJson('/api/v1/profile')->assertOk()
            ->assertJsonPath('data.avatar', $profile->json('data.avatar'));
        $download = $this->withHeaders($headers)->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertTrue($download->headers->hasCacheControlDirective('no-store'));
        $this->assertSame($photo, $download->streamedContent());
    }

    public function test_mobile_upload_requires_owner_csrf_valid_bytes_and_single_completion(): void
    {
        $disk = Storage::fake(config('filesystems.portal_disk', config('filesystems.default', 'local')));
        $login = function ($email) {
            [$user] = $this->createCustomer($email);
            $result = $this->withHeader('X-NWC-Mobile-Client', '1')->postJson('/api/v1/auth/login', [
                'identifier'=>$email, 'password'=>'password',
            ])->assertOk();
            return ['X-NWC-Mobile-Client'=>'1', 'Authorization'=>'Bearer '.$result->json('meta.mobileSession.token'),
                'X-CSRF-Token'=>$result->json('meta.mobileSession.csrfToken')];
        };
        $owner = $login('upload-owner@example.test');
        $other = $login('upload-other@example.test');
        $bytes = "%PDF-1.4\n%%EOF\n";
        $meta = ['fileName'=>'proof.pdf', 'contentType'=>'application/pdf',
            'sizeBytes'=>strlen($bytes), 'purpose'=>'shipment-evidence'];
        $path = '/api/v1/files/';
        $this->withHeaders($owner)->postJson($path.'upload-intents', ['purpose'=>'profile-photo']+$meta)->assertStatus(415);
        $intent = $this->withHeaders($owner)->postJson($path.'upload-intents', $meta)->assertCreated();
        $id = $intent->json('data.fileId');
        $file = DB::table('customer_portal_files')->where('file_id',$id)->first();
        $put = fn ($h,$body) => $this->call('PUT', $path.$id.'/content', [], [], [], [
            'HTTP_ACCEPT'=>'application/json', 'HTTP_AUTHORIZATION'=>$h['Authorization'],
            'HTTP_X_NWC_MOBILE_CLIENT'=>'1', 'HTTP_X_CSRF_TOKEN'=>$h['X-CSRF-Token'],
            'CONTENT_TYPE'=>'application/pdf',
        ], $body);
        $put(['X-CSRF-Token'=>'invalid']+$owner,$bytes)->assertStatus(419);
        $put($other,$bytes)->assertNotFound();
        $put($owner,'short')->assertUnprocessable();
        $put($owner,str_repeat('x',strlen($bytes)))->assertStatus(415);
        $disk->assertMissing($file->storage_key);
        $disk->put($file->storage_key, 'short');
        $this->withHeaders($owner)->postJson($path.$id.'/complete')->assertUnprocessable();
        $put($owner,$bytes)->assertNoContent();
        $this->withHeaders($other)->postJson($path.$id.'/complete')->assertNotFound();
        foreach ([1,2] as $i) {
            $this->withHeaders($owner)->postJson($path.$id.'/complete')->assertStatus(202);
            $this->assertDatabaseHas('customer_portal_files',['file_id'=>$id,'revision'=>2,'status'=>'scan_pending']);
        }
        $put($owner,$bytes)->assertNotFound();
    }

    public function test_customer_can_only_list_owned_shipments()
    {
        list($userA, $clientA) = $this->createCustomer('a@example.test');
        list(, $clientB) = $this->createCustomer('b@example.test');

        $this->createShipment($clientA, 'OWNED-A');
        $this->createShipment($clientB, 'PRIVATE-B');

        $response = $this->actingAs($userA, 'web')->getJson('/api/v1/shipments');

        $response->assertOk()
            ->assertJsonFragment(['trackingNumber' => 'OWNED-A'])
            ->assertJsonMissing(['trackingNumber' => 'PRIVATE-B']);
    }

    public function test_customer_cannot_read_another_customers_shipment_by_id()
    {
        list($userA) = $this->createCustomer('a2@example.test');
        list(, $clientB) = $this->createCustomer('b2@example.test');
        $shipment = $this->createShipment($clientB, 'PRIVATE-B2');

        $response = $this->actingAs($userA, 'web')->getJson('/api/v1/shipments/' . $shipment->id);

        $response->assertNotFound();
    }

    public function test_public_tracking_does_not_expose_private_customer_fields()
    {
        list(, $client) = $this->createCustomer('public@example.test');
        $this->createShipment($client, 'PUBLIC-123', [
            'amount_to_be_collected' => 120,
        ]);

        $response = $this->getJson('/api/v1/public/tracking/PUBLIC-123');

        $response->assertOk()
            ->assertJsonPath('data.trackingNumber', 'PUBLIC-123');
        $this->assertArrayNotHasKey('customerId', $response->json('data'));
        $this->assertArrayNotHasKey('price', $response->json('data'));
    }

    public function test_reference_data_exposes_configured_branch_geography_for_mobile_route_guards()
    {
        $branch = $this->createBranch();
        $country = Country::where('name', 'Zambia')->firstOrFail();
        $state = State::where('name', 'Lusaka')->firstOrFail();
        $branch->update(['country_id' => $country->id, 'state_id' => $state->id]);

        $this->getJson('/api/v1/reference-data')->assertOk()
            ->assertJsonPath('data.offices.0.country', 'Zambia')
            ->assertJsonPath('data.offices.0.countryCode', 'ZM')
            ->assertJsonPath('data.offices.0.city', 'Lusaka');
    }

    public function test_saved_places_preserve_map_coordinates()
    {
        list($user) = $this->createCustomer('places@example.test');
        $this->createBranch();

        $response = $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/saved-places', [
                'label' => 'Home',
                'detail' => 'Roma, Lusaka',
                'city' => 'Lusaka',
                'country' => 'Zambia',
                'latitude' => -15.3665,
                'longitude' => 28.3206,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.city', 'Lusaka')
            ->assertJsonPath('data.country', 'Zambia')
            ->assertJsonPath('data.lat', -15.3665)
            ->assertJsonPath('data.lng', 28.3206);
    }

    public function test_unsafe_authenticated_requests_require_the_portal_csrf_header()
    {
        list($user) = $this->createCustomer('csrf@example.test');

        $response = $this->actingAs($user, 'web')->postJson('/api/v1/auth/logout');

        $response->assertStatus(419)
            ->assertJsonPath('error.code', 'CSRF_TOKEN_MISMATCH');
    }

    public function test_local_preview_is_advisory_and_uses_server_rates_and_distance()
    {
        [$customer] = $this->createCustomer('preview@example.test');
        ShipmentSetting::create(['key' => 'mobile_pricing_local_advance_enabled', 'value' => '0']);
        ShipmentSetting::create(['key' => 'mobile_pricing_local_base_fee', 'value' => '50']);
        ShipmentSetting::create(['key' => 'mobile_pricing_local_per_km', 'value' => '5']);
        ShipmentSetting::create(['key' => 'mobile_pricing_local_small_van_fee', 'value' => '10']);
        config(['nwc_routes.provider' => 'straight_line']);
        $body = ['service' => 'local', 'bookingType' => 'local_delivery', 'vehicleType' => 'small_van',
            'pickup' => ['city' => 'Lusaka', 'latitude' => -15.3665, 'longitude' => 28.3206],
            'destination' => ['city' => 'Lusaka', 'latitude' => -15.4162, 'longitude' => 28.3074],
            'distanceKm' => 999, 'cargo' => ['items' => [], 'fragile' => false]];
        $post = fn () => $this->actingAs($customer, 'web')->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')->postJson('/api/v1/bookings/quote', $body);
        $quote = $post()->assertCreated()->assertJsonPath('data.breakdown.pricingStatus', 'pending_operations_pricing')
            ->assertJsonPath('data.distanceSource', 'straight_line');
        $this->assertLessThan(10, $quote->json('data.distanceKm'));
        $this->assertEquals(60 + 5 * $quote->json('data.distanceKm'), $quote->json('data.breakdown.estimatedTotal'));
        $this->assertEquals(0, $quote->json('data.total'));
        $this->assertEquals(0, $quote->json('data.quotePayload.total'));
        config(['nwc_routes.provider' => 'unavailable']);
        $this->assertArrayNotHasKey('estimatedTotal', $post()->assertCreated()->json('data.breakdown'));
        config(['nwc_routes.provider' => 'straight_line']);
        ShipmentSetting::where('key', 'mobile_pricing_local_base_fee')->update(['value' => '0']);
        $this->assertArrayNotHasKey('estimatedTotal', $post()->assertCreated()->json('data.breakdown'));
    }

    public function test_manual_pricing_allows_unpriced_bookings_but_cannot_bypass_advance_pricing()
    {
        [$customer] = $this->createCustomer('manual-booking@example.test');
        $branch = $this->createBranch();
        foreach (['local' => 'local_delivery', 'import' => 'international_import'] as $service => $type) {
            $request = ['service' => $service, 'bookingType' => $type,
                'pickup' => ['city' => 'Lusaka', 'latitude' => -15.3665, 'longitude' => 28.3206],
                'destination' => ['city' => 'Lusaka', 'latitude' => -15.4162, 'longitude' => 28.3074],
                'cargo' => ['items' => [], 'totalWeight' => 4, 'fragile' => false]];
            $post = fn ($url, $body = []) => $this->actingAs($customer, 'web')->withSession(['_token' => 'test-csrf-token'])
                ->withHeader('X-CSRF-Token', 'test-csrf-token')->postJson($url, $body);
            $quote = $post('/api/v1/bookings/quote', $request)->assertCreated()
                ->assertJsonPath('data.breakdown.pricingStatus', 'pending_operations_pricing')
                ->assertJsonPath('data.formattedTotal', 'Price to be confirmed by our team');
            $draft = $post('/api/v1/shipment-drafts', ['payload' => [
                'service' => $service,
                'form' => ['pickup' => 'Roma, Lusaka', 'destination' => 'Longacres, Lusaka',
                    'pickupLatitude' => -15.3665, 'pickupLongitude' => 28.3206,
                    'destinationLatitude' => -15.4162, 'destinationLongitude' => 28.3074,
                    'pickupBranchId' => (string) $branch->id, 'recipient' => 'Test recipient', 'phone' => '+260970000000'],
                'cargoRows' => [['name' => 'Box', 'quantity' => 1]],
                'pricing' => ['request' => $request, 'quotePayload' => $quote->json('data.quotePayload'),
                    'quoteSignature' => $quote->json('data.quoteSignature'), 'quoteSource' => 'server'],
            ]])->assertCreated();
            $toggle = ShipmentSetting::create(['key' => 'mobile_pricing_' . $service . '_advance_enabled', 'value' => '1']);
            $post('/api/v1/shipment-drafts/' . $draft->json('data.id') . '/submit')
                ->assertStatus(422)->assertJsonPath('error.code', 'QUOTE_REQUIRED');
            $toggle->update(['value' => '0']);
            $post('/api/v1/shipment-drafts/' . $draft->json('data.id') . '/submit')->assertCreated()
                ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.price.amountMinor', 0);
        }
    }

    public function test_mobile_pricing_uses_enabled_branch_route_rates_and_rejects_reverse_route()
    {
        ShipmentSetting::create(['key' => 'mobile_pricing_intercity_advance_enabled', 'value' => '1']);
        list($customer) = $this->createCustomer('route-pricing@example.test');
        $origin = $this->createBranch();
        $destinationUser = User::create([
            'name' => 'Kitwe Branch',
            'email' => 'kitwe-branch@example.test',
            'password' => Hash::make('password'),
            'role' => 3,
            'verified' => true,
        ]);
        $destination = Branch::create([
            'code' => 2,
            'user_id' => $destinationUser->id,
            'name' => 'Kitwe Branch',
            'email' => 'kitwe@example.test',
            'address' => 'Kitwe, Zambia',
            'is_archived' => 0,
        ]);
        $pricing = app(MobilePricingSettings::class);
        foreach ([
            'enabled' => 1,
            'base_fee' => 100,
            'per_km' => 0,
            'per_kg' => 5,
            'fragile_fee' => 7,
            'container_fee' => 20,
        ] as $field => $value) {
            ShipmentSetting::create([
                'key' => $pricing->routeKey('intercity', $origin->id, $destination->id, $field),
                'value' => $value,
            ]);
        }

        $payload = [
            'service' => 'intercity',
            'bookingType' => 'city_to_city',
            'pickup' => ['city' => 'Lusaka', 'branchId' => (string) $origin->id, 'latitude' => -15.3875, 'longitude' => 28.3228],
            'destination' => ['city' => 'Kitwe', 'branchId' => (string) $destination->id, 'latitude' => -12.8024, 'longitude' => 28.2132],
            'cargo' => ['items' => [['name'=>'Carton','quantity'=>2,'weight'=>1]], 'totalWeight' => 2, 'fragile' => true, 'packageType' => 'container'],
        ];
        $request = fn (array $body) => $this->actingAs($customer, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/bookings/quote', $body);

        $request($payload)->assertCreated()
            ->assertJsonPath('data.total', 137)
            ->assertJsonPath('data.breakdown.pricingStatus', 'priced');

        $payload['pickup']['branchId'] = (string) $destination->id;
        $payload['destination']['branchId'] = (string) $origin->id;
        $request($payload)->assertStatus(422)->assertJsonPath('error.code', 'UNSUPPORTED_ROUTE');
    }

    public function test_admin_can_store_mobile_pricing_without_schema_changes()
    {
        $admin = User::create([
            'name' => 'Pricing Admin',
            'email' => 'pricing-admin@example.test',
            'password' => Hash::make('password'),
            'role' => 1,
            'verified' => true,
        ]);
        $origin = $this->createBranch();
        $destinationUser = User::create([
            'name' => 'Destination Branch',
            'email' => 'destination-branch@example.test',
            'password' => Hash::make('password'),
            'role' => 3,
            'verified' => true,
        ]);
        $destination = Branch::create([
            'code' => 2,
            'user_id' => $destinationUser->id,
            'name' => 'Destination Branch',
            'email' => 'destination@example.test',
            'is_archived' => 0,
        ]);

        $this->app->detectEnvironment(fn () => 'staging');
        $this->withSession(['_token'=>str_repeat('x',40)]);
        $this->actingAs($admin)->post(route('shipments.settings.fees.mobile-pricing.store'), [
            '_token'=>csrf_token(),
            'rider_payment'=>'arrival', 'rider_rate'=>'17.25',
            'currency' => 'ZMW',
            'pricing' => ['local_base_fee' => 55, 'local_per_km' => 6, 'local_per_kg' => 2],
            'advance_pricing' => ['local' => 1, 'intercity' => 0, 'import' => 0],
            'intercity_routes' => [
                $origin->id => [
                    $destination->id => ['enabled' => 1, 'base_fee' => 100, 'per_km' => 2, 'per_kg' => 5],
                ],
            ],
        ])->assertRedirect();

        $pricing = app(MobilePricingSettings::class);
        $this->assertDatabaseHas('shipment_settings', ['key' => 'mobile_pricing_local_base_fee', 'value' => '55']);
        $this->assertDatabaseHas('shipment_settings', ['key' => 'mobile_pricing_local_advance_enabled', 'value' => '1']);
        $this->assertDatabaseHas('shipment_settings', ['key'=>'local_rider_payment','value'=>'arrival']);
        $this->assertDatabaseHas('shipment_settings', ['key'=>'local_rider_rate_bps','value'=>'1725']);
        $this->assertDatabaseHas('shipment_settings', ['key' => 'mobile_pricing_import_advance_enabled', 'value' => '0']);
        $this->assertDatabaseHas('shipment_settings', [
            'key' => $pricing->routeKey('intercity', $origin->id, $destination->id, 'enabled'),
            'value' => '1',
        ]);
    }

    public function test_google_distance_is_server_owned_and_bound_to_the_booking(): void
    {
        [$user] = $this->createCustomer('route@example.test');
        ShipmentSetting::create(['key'=>'mobile_pricing_currency','value'=>'ZMW']);
        $this->createBranch();
        ShipmentSetting::create(['key'=>'mobile_pricing_local_advance_enabled','value'=>'1']);
        $file = tempnam(sys_get_temp_dir(),'routing-');
        file_put_contents($file,str_repeat('x',32));
        config(['nwc_routes.provider'=>'google','nwc_routes.key_file'=>$file,'nwc_routes.socket'=>'',
            'customerportalapi.booking_pricing.services.local.base_fee'=>55,
            'customerportalapi.booking_pricing.services.local.per_km'=>6,
            'customerportalapi.booking_pricing.services.local.per_kg'=>2]);
        $post = fn ($url,$body=[]) => $this->actingAs($user,'web')->withSession(['_token'=>'csrf'])
            ->withHeader('X-CSRF-Token','csrf')->postJson('/api/v1/'.$url,$body);
        $items = [['name'=>'Box','quantity'=>2,'weight'=>2]];
        $request = ['service'=>'local','bookingType'=>'local_delivery','distanceKm'=>0.1,
            'pickup'=>['latitude'=>-15.3665,'longitude'=>28.3206],
            'destination'=>['latitude'=>-15.4162,'longitude'=>28.3074],
            'cargo'=>['items'=>$items,'totalWeight'=>4,'fragile'=>false]];
        Http::fakeSequence()->push(['routes'=>[['distanceMeters'=>8250,'duration'=>'1201s']]])
            ->push(['error'=>['message'=>'sensitive upstream message']],503)->push(['routes'=>[]]);
        try {
            $post('bookings/quote',['cargo'=>['totalWeight'=>1]+$request['cargo']]+$request)->assertStatus(422);
            $post('bookings/quote',['pickup'=>['latitude'=>0,'longitude'=>0]]+$request)->assertStatus(422);
            Http::assertNothingSent();
            $quote = $post('bookings/quote',$request)->assertCreated()->assertJsonPath('data.total',112.5)
                ->assertJsonPath('data.currency','ZMW')->assertJsonPath('data.quotePayload.currency','ZMW')
                ->assertJsonPath('data.formattedTotal','K 112.50')
                ->assertJsonPath('data.distanceKm',8.25)->assertJsonPath('data.distanceSource','google_routes')
                ->assertJsonPath('data.estimatedDurationMinutes',21)->json('data');
            Http::assertSent(fn ($r) => $r->url()==='https://routes.googleapis.com/directions/v2:computeRoutes'
                && $r->hasHeader('X-Goog-Api-Key',str_repeat('x',32)) && !isset($r['cargo'])
                && $r['origin']['location']['latLng']===$request['pickup']);
            $payload = ['service'=>'local','form'=>['pickup'=>'Roma','destination'=>'CBD','recipient'=>'Recipient','phone'=>'260970000000',
                'pickupLatitude'=>-15.3665,'pickupLongitude'=>28.3206,'destinationLatitude'=>-15.4162,'destinationLongitude'=>28.3074,
                'distanceKm'=>0.1], 'cargoRows'=>$items,'pricing'=>['request'=>$request,'quoteSource'=>'server',
                    'quotePayload'=>$quote['quotePayload'],'quoteSignature'=>$quote['quoteSignature']]];
            $submit = function ($payload) use ($post) {
                $id = $post('shipment-drafts',compact('payload'))->assertCreated()->json('data.id');
                return $post("shipment-drafts/$id/submit");
            };
            $submit(array_replace_recursive($payload,['pricing'=>['quotePayload'=>['currency'=>'USD']]]))
                ->assertStatus(422)->assertJsonPath('error.code','QUOTE_REQUIRED');
            $submit(array_replace_recursive($payload,['form'=>['destinationLatitude'=>-15.415]]))
                ->assertStatus(422)->assertJsonPath('error.code','QUOTE_REQUIRED');
            $submit(array_replace_recursive($payload,['cargoRows'=>[['quantity'=>5]]]))->assertStatus(422);
            $submit($payload)->assertCreated();
            $booking = OnlineBookingRequest::sole();
            $this->assertSame(8.25,$booking->payload['form']['distanceKm']);
            $this->assertEquals(4,$booking->total_weight);
            Http::assertSentCount(1);
            foreach ([503,200] as $_) {
                $post('bookings/quote',$request)->assertStatus(503)->assertJsonPath('error.code','ROUTE_UNAVAILABLE')
                    ->assertDontSee('sensitive upstream message');
            }
        } finally {
            unlink($file);
        }
        $post('bookings/quote',$request)->assertStatus(503);
        Http::assertSentCount(3);
    }

    public function test_customer_draft_submit_creates_booking_before_staff_acceptance()
    {
        ShipmentSetting::create(['key' => 'mobile_pricing_local_advance_enabled', 'value' => '1']);
        list($user, $client) = $this->createCustomer('draft-submit@example.test');
        $branch = $this->createBranch();
        Package::create(['name' => 'General cargo', 'cost' => 0]);
        config([
            'customerportalapi.booking_pricing.services.local.base_fee' => 55,
            'customerportalapi.booking_pricing.services.local.per_km' => 6,
            'customerportalapi.booking_pricing.services.local.per_kg' => 0,
        ]);

        $quoteRequest = [
            'service' => 'local',
            'bookingType' => 'local_delivery',
            'pickup' => ['city' => 'Lusaka', 'area' => 'Roma', 'latitude' => -15.3665, 'longitude' => 28.3206],
            'destination' => ['city' => 'Lusaka', 'area' => 'Longacres', 'latitude' => -15.4162, 'longitude' => 28.3074],
            'vehicleType' => 'scooter',
            'cargo' => ['items' => [], 'totalWeight' => 4, 'fragile' => false],
        ];
        $quoteResponse = $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/bookings/quote', $quoteRequest);
        $quoteResponse->assertCreated()->assertJsonPath('data.source', 'server');

        $draftResponse = $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/shipment-drafts', [
                'payload' => [
                    'service' => 'local',
                    'form' => [
                        'pickup' => 'Roma, Lusaka',
                        'destination' => 'Longacres, Lusaka',
                        'pickupLatitude' => -15.3665,
                        'pickupLongitude' => 28.3206,
                        'destinationLatitude' => -15.4162,
                        'destinationLongitude' => 28.3074,
                        'pickupBranchId' => (string) $branch->id,
                        'recipient' => 'George Munganga',
                        'phone' => '+260971000000',
                    ],
                    'cargoRows' => [
                        ['name' => 'Shoes', 'quantity' => 2, 'weight' => 3.5, 'amount' => '$42.50'],
                        ['name' => 'Phone case', 'quantity' => 1, 'weight' => 0.5, 'amount' => '7.50'],
                    ],
                    'pricing' => [
                        'request' => $quoteRequest,
                        'quotePayload' => $quoteResponse->json('data.quotePayload'),
                        'quoteSignature' => $quoteResponse->json('data.quoteSignature'),
                        'quoteSource' => 'server',
                    ],
                ],
            ]);

        $draftResponse->assertCreated();

        $submitResponse = $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')
            ->postJson('/api/v1/shipment-drafts/' . $draftResponse->json('data.id') . '/submit');

        $submitResponse->assertCreated()
            ->assertJsonPath('data.customerId', (string) $client->id)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.packageName', 'Shoes');

        $booking = OnlineBookingRequest::where('client_id', $client->id)->firstOrFail();
        $this->assertSame('pending', $booking->status);
        $this->assertNull($booking->shipment_id);
        $this->assertSame(0, Shipment::where('client_id', $client->id)->count());
        $this->actingAs($user, 'web')->getJson('/api/v1/bookings/' . $booking->id)
            ->assertOk()->assertJsonPath('data.status', 'pending');

        $admin = User::create([
            'name' => 'Booking Manager', 'email' => 'booking-manager@example.test',
            'password' => Hash::make('password'), 'role' => 1, 'verified' => true,
        ]);
        $shipment = app(OnlineBookingService::class)->convertToShipment($booking, $admin);
        $this->assertSame('accepted', $booking->fresh()->status);
        $this->assertSame($shipment->id, (int) $booking->fresh()->shipment_id);
        $this->assertSame($shipment->id, app(OnlineBookingService::class)->convertToShipment($booking, $admin)->id);
        $this->assertSame($branch->id, (int) $shipment->branch_id);
        $this->assertSame(Shipment::REQUESTED_STATUS, (int) $shipment->status_id);
        $this->assertEquals(4.0, (float) $shipment->total_weight);
        $this->assertEquals((float) $quoteResponse->json('data.total'), (float) $shipment->shipping_cost);
        $this->assertEquals((float) $quoteResponse->json('data.total'), (float) $shipment->amount_to_be_collected);
        $this->assertCount(2, $shipment->packageShipments);
    }

    public function test_manually_priced_services_submit_without_a_quote()
    {
        $branch = $this->createBranch();
        Package::create(['name' => 'General cargo', 'cost' => 0]);

        foreach (['custom'] as $service) {
            list($user, $client) = $this->createCustomer($service . '-booking@example.test');
            $draftResponse = $this->actingAs($user, 'web')
                ->withSession(['_token' => 'test-csrf-token'])
                ->withHeader('X-CSRF-Token', 'test-csrf-token')
                ->postJson('/api/v1/shipment-drafts', [
                    'payload' => [
                        'service' => $service,
                        'form' => [
                            'pickup' => 'Lusaka, Zambia',
                            'destination' => 'Kitwe, Zambia',
                            'pickupLatitude' => -15.3875,
                            'pickupLongitude' => 28.3228,
                            'destinationLatitude' => -12.8024,
                            'destinationLongitude' => 28.2132,
                            'pickupBranchId' => (string) $branch->id,
                            'recipient' => 'Test Recipient',
                            'phone' => '+260971000000',
                        ],
                        'cargoRows' => [
                            ['name' => 'General cargo', 'quantity' => 1],
                        ],
                    ],
                ]);

            $draftResponse->assertCreated();
            $this->actingAs($user, 'web')
                ->withSession(['_token' => 'test-csrf-token'])
                ->withHeader('X-CSRF-Token', 'test-csrf-token')
                ->postJson('/api/v1/shipment-drafts/' . $draftResponse->json('data.id') . '/submit')
                ->assertCreated()
                ->assertJsonPath('data.customerId', (string) $client->id)
                ->assertJsonPath('data.status', 'pending');

            $booking = OnlineBookingRequest::where('client_id', $client->id)->firstOrFail();
            $this->assertSame($service, $booking->service);
            $this->assertEquals(0, (float) $booking->quoted_amount);
            $this->assertNull($booking->shipment_id);
        }
    }

    public function test_out_of_zone_draft_submission_does_not_create_a_booking()
    {
        [$user, $client] = $this->createCustomer('zone-check@example.test');
        $request = fn ($url, $body = []) => $this->actingAs($user, 'web')
            ->withSession(['_token' => 'test-csrf-token'])
            ->withHeader('X-CSRF-Token', 'test-csrf-token')->postJson($url, $body);
        foreach (['local', 'intercity'] as $service) {
            $draft = $request('/api/v1/shipment-drafts', ['payload' => [
                'service' => $service,
                'form' => ['pickup' => 'Lusaka', 'destination' => 'Harare',
                    'pickupLatitude' => -15.3875, 'pickupLongitude' => 28.3228,
                    'destinationLatitude' => -17.8252, 'destinationLongitude' => 31.0335],
            ]])->assertCreated();
            $request('/api/v1/shipment-drafts/' . $draft->json('data.id') . '/submit')->assertStatus(422);
        }
        $this->assertSame(0, OnlineBookingRequest::where('client_id', $client->id)->count());
    }

    public function test_reference_cards_only_allow_explicit_staging_general_cargo_estimates(): void
    {
        $hub = $this->createBranch();
        $origin = Branch::create(['code'=>19,'user_id'=>$hub->user_id,'name'=>'Origin',
            'email'=>'origin@example.test','address'=>'China','is_archived'=>0]);
        $input = ['service'=>'import','transportMode'=>'air','pickup'=>['branchId'=>$origin->id],
            'receivingHub'=>['branchId'=>$hub->id],'cargo'=>['totalWeight'=>4]];
        $card = ['origin_id'=>$origin->id,'method'=>'air','active'=>'0','booking_enabled'=>'0','category'=>'general'];
        $id = DB::table('billing_shipping_tariffs')->insertGetId(['service_id'=>88,'branch_id'=>$hub->id,
            'configuration'=>json_encode($card)]);
        $quote = app(\Modules\CustomerPortalApi\Services\Pricing\ImportTariffQuote::class);
        $blocked = function (array $request, bool $preview = true) use ($quote) {
            try {
                $quote->calculate($request, [], $preview);
                $this->fail('A binding, unapproved or specialized route cannot use the preview override');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('confirmed', $e->getMessage());
            }
        };
        $this->app->detectEnvironment(fn () => 'staging');
        $blocked($input);
        config(['mobile_staging.import_reference_ids'=>[(string)$id]]);
        $this->assertNull($quote->calculate($input, [], true));
        $blocked($input, false);
        $blocked(['cargo'=>['category'=>'heavy']] + $input);
        $this->app->detectEnvironment(fn () => 'production');
        $blocked($input);
        $this->app->detectEnvironment(fn () => 'staging');
        $toggle = ShipmentSetting::create(['key'=>'mobile_pricing_import_advance_enabled','value'=>'1']);
        $blocked($input);
        $toggle->update(['value'=>'0']);
        DB::table('billing_shipping_tariffs')->where('id',$id)->update([
            'configuration'=>json_encode(['active'=>'1'] + $card)]);
        $blocked($input);
    }

    public function test_import_estimate_and_signed_review_request_remain_separate_from_payment()
    {
        [$user, $client] = $this->createCustomer('import-preview@example.test');
        $branch = $this->createBranch();
        $branch->update(['country_id'=>Country::where('iso2','ZM')->value('id')]);
        $china = Country::create(['name'=>'China','iso2'=>'CN','iso3'=>'CHN','latitude'=>0,'longitude'=>0,'covered'=>1]);
        $origin = Branch::create(['code'=>19,'user_id'=>$branch->user_id,'name'=>'Fixture origin',
            'email'=>'booking-origin@example.test','address'=>'China','country_id'=>$china->id,'is_archived'=>0]);
        $fixtures = json_decode(file_get_contents(base_path('tests/fixtures/mobile-booking-v1.json')),true,512,JSON_THROW_ON_ERROR);
        $fixtures['import']['form']['pickupBranchId']=(string)$origin->id;
        $fixtures['import']['form']['destinationBranchId']=(string)$branch->id;
        $payload=$fixtures['import'];
        $input=$payload['pricing']['request'];
        $input['pickup']['branchId']=(string)$origin->id;
        $input['destination']['branchId']=$input['receivingHub']['branchId']=(string)$branch->id;
        $pricing=app(MobilePricingSettings::class);
        $setting=fn ($key,$value)=>ShipmentSetting::updateOrCreate(['key'=>$key],['value'=>$value]);
        $setting('mobile_pricing_currency','USD');
        $toggle=$setting('mobile_pricing_import_advance_enabled','0');
        foreach (['enabled'=>1,'base_fee'=>10,'per_kg'=>5] as $field=>$value) {
            $setting($pricing->routeKey('import',$origin->id,$branch->id,$field,'air'),(string)$value);
        }
        $this->actingAs($user,'web')->withSession(['_token'=>'price-csrf'])->withHeader('X-CSRF-Token','price-csrf');
        $post=fn()=>$this->postJson('/api/v1/bookings/quote',$input)->assertCreated()->assertJsonPath('data.currency','USD');
        $post()->assertJsonPath('data.total',0)->assertJsonPath('data.breakdown.estimatedTotal',30);
        $setting('mobile_pricing_currency','ZMW');
        DB::table('currency_exchange_rates')->updateOrInsert(['from_currency'=>'ZMW','to_currency'=>'USD'],['exchange_rate'=>0.04]);
        $post()->assertJsonPath('data.total',0)->assertJsonPath('data.breakdown.estimatedTotal',1.2);
        $setting('mobile_pricing_intercity_base_fee','50');
        $setting('mobile_pricing_intercity_per_kg','5');
        $setting('mobile_pricing_intercity_per_km','0');
        $door = $input;
        $door['receivingHub'] += ['latitude'=>-15.3875,'longitude'=>28.3228];
        $door['destination'] = ['city'=>'Kitwe','latitude'=>-12.8024,'longitude'=>28.2132];
        $door['onwardDelivery'] = 'intercity';
        // Freight 30 + domestic base 50 + 4 kg x 5 = 100 ZMW at the fixture rate.
        $this->postJson('/api/v1/bookings/quote',$door)->assertCreated()
            ->assertJsonPath('data.currency','USD')->assertJsonPath('data.breakdown.estimatedTotal',4);
        $toggle->update(['value'=>'1']);
        $this->postJson('/api/v1/bookings/quote',$door)->assertCreated()
            ->assertJsonPath('data.total',4)->assertJsonPath('data.breakdown.pricingStatus','priced');
        $setting('mobile_pricing_local_base_fee','20');
        $setting('mobile_pricing_local_per_km','0');
        $setting('mobile_pricing_local_per_kg','0');
        $localDoor = $door;
        $localDoor['onwardDelivery'] = 'local';
        $localDoor['destination'] = ['city'=>'Lusaka','latitude'=>-15.4162,'longitude'=>28.3074];
        $this->postJson('/api/v1/bookings/quote',$localDoor)->assertCreated()
            ->assertJsonPath('data.total',2)->assertJsonPath('data.currency','USD');
        foreach (['enabled'=>1,'base_fee'=>20,'per_kg'=>5] as $field=>$value) {
            $setting($pricing->routeKey('import',$origin->id,$branch->id,$field,'sea'),(string)$value);
        }
        $sea = $door;
        $sea['transportMode'] = 'sea';
        $this->postJson('/api/v1/bookings/quote',$sea)->assertCreated()
            ->assertJsonPath('data.total',4.4)->assertJsonPath('data.currency','USD');
        $door['destination']['latitude']=0;
        $this->postJson('/api/v1/bookings/quote',$door)->assertCreated()
            ->assertJsonPath('data.total',0)->assertJsonPath('data.breakdown.pricingStatus','pending_operations_pricing');
        $setting('mobile_pricing_currency','USD');
        $toggle->update(['value'=>'1']);
        $post()->assertJsonPath('data.total',30)->assertJsonPath('data.breakdown.pricingStatus','priced');
        $setting($pricing->routeKey('import',$origin->id,$branch->id,'base_fee','air'),'0');
        $pending=$post()->assertJsonPath('data.total',0)->assertJsonPath('data.breakdown.pricingStatus','pending_operations_pricing');
        $payload['pricing']=['request'=>$input,'quoteSource'=>'server','quotePayload'=>$pending->json('data.quotePayload'),
            'quoteSignature'=>$pending->json('data.quoteSignature')];
        $id=$this->postJson('/api/v1/shipment-drafts',['payload'=>$payload])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/shipment-drafts/'.$id.'/submit')->assertCreated()->assertJsonPath('data.status','pending');
        $booking=OnlineBookingRequest::where('client_id',$client->id)->where('service','import')->firstOrFail();
        $this->assertSame('USD',$booking->currency);
        $this->assertEquals(0,$booking->quoted_amount);
        $this->assertNull($booking->shipment_id);
    }

    public function test_versioned_mobile_booking_validation_preserves_drafts_and_rejects_invalid_submissions()
    {
        [$user, $client] = $this->createCustomer('booking-validation@example.test');
        $branch = $this->createBranch();
        $branch->update(['country_id'=>Country::where('iso2','ZM')->value('id')]);
        $china = Country::create(['name'=>'China','iso2'=>'CN','iso3'=>'CHN','latitude'=>0,'longitude'=>0,'covered'=>1]);
        $origin = Branch::create(['code'=>19,'user_id'=>$branch->user_id,'name'=>'Fixture origin',
            'email'=>'booking-origin@example.test','address'=>'China','country_id'=>$china->id,'is_archived'=>0]);
        $fixtures = json_decode(file_get_contents(base_path('tests/fixtures/mobile-booking-v1.json')),true,512,JSON_THROW_ON_ERROR);
        $fixtures['import']['form']['pickupBranchId']=(string)$origin->id;
        $fixtures['import']['form']['destinationBranchId']=(string)$branch->id;
        foreach (['local','intercity','import'] as $svc) {
            ShipmentSetting::updateOrCreate(['key'=>'mobile_pricing_'.$svc.'_advance_enabled'],['value'=>'0']);
        }
        $this->actingAs($user,'web')->withSession(['_token'=>'booking-csrf'])->withHeader('X-CSRF-Token','booking-csrf');
        $create = fn ($payload) => $this->postJson('/api/v1/shipment-drafts',['payload'=>$payload])
            ->assertCreated()->json('data.id');
        $submit = fn ($id) => $this->postJson('/api/v1/shipment-drafts/'.$id.'/submit');
        $baseline=OnlineBookingRequest::where('client_id',$client->id)->count();
        $partial=$fixtures['local']; $partial['cargoRows'][0]['quantity']=0;
        $id=$create($partial);
        $submit($id)->assertStatus(422);
        $this->getJson('/api/v1/shipment-drafts/'.$id)->assertOk()->assertJsonPath('data.status','draft');
        $badBranch=$fixtures['import']; $badBranch['form']['pickupBranchId']=(string)$branch->id;
        $submit($create($badBranch))->assertStatus(422);
        $missingBranch=$fixtures['import']; $missingBranch['form']['pickupBranchId']='999999';
        $submit($create($missingBranch))->assertStatus(422);
        $this->assertEquals($baseline,OnlineBookingRequest::where('client_id',$client->id)->count());
        foreach ($fixtures as $service=>$payload) {
            if ($service === 'intercity') {
                $submit($create($payload))->assertStatus(422)->assertJsonPath('error.code','QUOTE_REQUIRED');
                foreach (['base_fee'=>50,'per_kg'=>3,'fragile_fee'=>6,'per_km'=>0,'container_fee'=>15] as $key=>$value) {
                    ShipmentSetting::updateOrCreate(['key'=>'mobile_pricing_intercity_'.$key],['value'=>(string)$value]);
                }
                $payload['form']['handling']='fragile';
                $payload['form']['packageType']='container';
                $request=['service'=>'intercity','bookingType'=>'city_to_city','schedule'=>'next_available',
                    'fulfilment'=>'door_delivery',
                    'pickup'=>['city'=>'Lusaka','latitude'=>-15.3665,'longitude'=>28.3206],
                    'destination'=>['city'=>'Kitwe','latitude'=>-12.8024,'longitude'=>28.2132],
                    'cargo'=>['items'=>$payload['cargoRows'],'totalWeight'=>4,'declaredValue'=>7,'fragile'=>true,'packageType'=>'container']];
                $empty=$request;
                unset($empty['cargo']['items'][0]['weight']);
                $this->postJson('/api/v1/bookings/quote',$empty)->assertStatus(422);
                $quote=$this->postJson('/api/v1/bookings/quote',$request)->assertCreated()->assertJsonPath('data.total',83);
                $payload['pricing']=['request'=>$request,'quotePayload'=>$quote->json('data.quotePayload'),
                    'quoteSignature'=>$quote->json('data.quoteSignature'),'quoteSource'=>'server'];
            }
            $submit($create($payload))->assertCreated()->assertJsonPath('data.status','pending');
            $booking=OnlineBookingRequest::where('client_id',$client->id)->where('service',$service)->latest('id')->firstOrFail();
            if ($service === 'intercity') {
                $response=$this->getJson('/api/v1/bookings/'.$booking->id)->assertOk()
                    ->assertJsonPath('data.routePoints.pickup.latitude',-15.3665)
                    ->assertJsonPath('data.routePoints.destination.longitude',28.2132);
                $this->assertArrayNotHasKey('deliveryDetails',$response->json('data'));
            }
            $this->assertEquals(4,(float)$booking->total_weight);
            $this->assertNull($booking->shipment_id);
        }
    }

    public function test_booking_submission_keys_recover_exact_receipts_and_guard_draft_revision_and_owner()
    {
        [$user,$client]=$this->createCustomer('booking-recovery@example.test');
        [$other,$otherClient]=$this->createCustomer('booking-recovery-other@example.test');
        $branch=$this->createBranch();
        $branch->update(['country_id'=>Country::where('iso2','ZM')->value('id')]);
        $fixtures=json_decode(file_get_contents(base_path('tests/fixtures/mobile-booking-v1.json')),true,512,JSON_THROW_ON_ERROR);
        $payload=$fixtures['custom'];
        $key='8d515700-512c-4d65-96d0-29aab5a78001';
        $base='/api/v1/shipment-drafts';
        $this->actingAs($user,'web')->withSession(['_token'=>'booking-recovery-csrf'])
            ->withHeaders(['X-CSRF-Token'=>'booking-recovery-csrf','X-NWC-Booking-Account'=>(string)$user->id,'Idempotency-Key'=>$key]);
        $this->getJson("$base/requests/$key")->assertOk()->assertJsonPath('data',null);
        $id=$this->postJson($base,['payload'=>$payload])->assertCreated()->assertJsonPath('data.submissionKey',$key)->json('data.id');
        $this->postJson($base,['payload'=>$payload])->assertOk()->assertJsonPath('data.id',$id);
        $this->assertEquals(1,\Modules\CustomerPortalApi\Models\PortalShipmentDraft::where('client_id',$client->id)->where('idempotency_key',$key)->count());
        $this->getJson("$base/requests/$key")->assertOk()->assertJsonPath('data.id',$id)->assertJsonPath('data.status','draft');
        $edited=$payload;$edited['form']['instructions']='Reviewed change';
        $this->postJson($base,['payload'=>$edited])->assertStatus(409);
        $this->withHeader('If-Match','1')->putJson("$base/$id",['payload'=>$edited])->assertOk()->assertJsonPath('data.revision',2);
        $this->withHeader('If-Match','1')->postJson("$base/$id/submit")->assertStatus(409);
        $receipt=$this->withHeader('If-Match','2')->postJson("$base/$id/submit")->assertCreated()->assertJsonPath('data.draftId',$id)->json('data');
        // Repeat with the original submitted revision, without validating an expired quote again.
        $this->postJson("$base/$id/submit")->assertOk()->assertJsonPath('data.id',$receipt['id'])->assertJsonPath('data.reference',$receipt['reference']);
        $this->getJson("$base/requests/$key")->assertOk()->assertJsonPath('data.booking.id',$receipt['id'])->assertJsonPath('data.status','submitted');
        $this->getJson("$base/$id/submission")->assertOk()->assertJsonPath('data.booking.draftId',$id);
        $this->withHeader('If-Match','3')->deleteJson("$base/$id")->assertStatus(409);
        $this->putJson("$base/$id",['payload'=>$payload])->assertStatus(409);
        $this->assertEquals(1,OnlineBookingRequest::where('client_id',$client->id)->count());
        $this->assertNull(OnlineBookingRequest::where('client_id',$client->id)->first()->shipment_id);
        $this->actingAs($other,'web')->withHeader('X-NWC-Booking-Account',(string)$user->id);
        $this->getJson("$base/$id/submission")->assertStatus(403);
        $this->withHeader('X-NWC-Booking-Account',(string)$other->id);
        $this->getJson("$base/requests/$key")->assertOk()->assertJsonPath('data',null);
        $this->getJson("$base/$id/submission")->assertStatus(404);
        $otherId=$this->postJson($base,['payload'=>$payload])->assertCreated()->json('data.id');
        $this->assertNotEquals($id,$otherId);
        $this->withHeader('If-Match','1')->deleteJson("$base/$otherId")->assertNoContent();
        $this->getJson("$base/requests/$key")->assertOk()->assertJsonPath('data.status','deleted')->assertJsonPath('data.payload',null);
        $this->postJson($base,['payload'=>$payload])->assertStatus(409);
        $this->assertEquals(0,OnlineBookingRequest::where('client_id',$otherClient->id)->count());
    }

    public function test_local_booking_cancellation_is_owned_conditional_and_feedback_is_optional()
    {
        [$user,$client] = $this->createCustomer('cancel@example.test');
        [$other] = $this->createCustomer('foreign@example.test');
        $booking = OnlineBookingRequest::create([
            'reference'=>'TEST-CANCEL', 'client_id'=>$client->id, 'branch_id'=>$this->createBranch()->id,
            'service'=>'local', 'status'=>'pending', 'pickup_address'=>'A', 'destination_address'=>'B',
            'recipient_name'=>'Test', 'recipient_phone'=>'12345', 'payload'=>[], 'submitted_at'=>now(),
        ]);
        $path = "/api/v1/bookings/{$booking->id}";
        $this->actingAs($other,'web')->withSession(['_token'=>'test-csrf-token'])->withHeader('X-CSRF-Token','test-csrf-token');
        $this->getJson($path)->assertStatus(404);
        $this->postJson("$path/cancel")->assertStatus(404);
        $this->actingAs($user,'web')->getJson($path)->assertOk()->assertJsonPath('data.deliveryDetails.recipient.phone','12345')
            ->assertJsonFragment(['allowedActions'=>['report_issue','cancel']]);
        $this->postJson("$path/cancel")->assertStatus(409);
        $this->withHeader('If-Match','1');
        $booking->update(['status'=>'approved']);
        $this->postJson("$path/cancel")->assertStatus(409);
        $booking->update(['status'=>'pending']);
        $this->postJson("$path/cancel")->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.revision',2)->assertJsonPath('data.cancellationFeeMinor',0);
        $this->postJson("$path/cancel")->assertStatus(409);
        $url = "$path/cancellation-feedback";
        $this->postJson($url,['reasons'=>['unknown']])->assertStatus(422);
        $this->postJson($url,['reasons'=>['delay','courier_requested','no_progress','courier_conduct']])->assertOk();
        $this->postJson($url,['reasons'=>['delay','courier_requested','no_progress','courier_conduct']])->assertOk();
        $this->postJson($url,['comment'=>'changed'])->assertStatus(409);
        $this->actingAs($other,'web')->postJson($url,['comment'=>'changed'])->assertStatus(404);
    }

    private function createCustomer($email)
    {
        $user = User::create([
            'name' => 'Portal Customer',
            'email' => $email,
            'password' => Hash::make('password'),
            'role' => 4,
            'verified' => true,
            'responsible_mobile' => '+260970000000',
        ]);

        $client = Client::create([
            'code' => 0,
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'responsible_name' => $user->name,
            'responsible_mobile' => $user->responsible_mobile,
            'is_archived' => 0,
        ]);
        $client->code = $client->id;
        $client->save();

        return [$user, $client];
    }

    private function createShipment($client, $code, array $overrides = [])
    {
        return Shipment::create(array_merge([
            'client_id' => $client->id,
            'code' => $code,
            'status_id' => Shipment::SAVED_STATUS,
            'type' => Shipment::DROPOFF,
            'shipping_date' => now()->toDateString(),
            'client_phone' => $client->responsible_mobile,
            'from_country_id' => 1,
            'from_state_id' => 1,
            'to_country_id' => 1,
            'to_state_id' => 1,
        ], $overrides));
    }

    private function createBranch()
    {
        $country = Country::create([
            'name' => 'Zambia',
            'iso3' => 'ZMB',
            'iso2' => 'ZM',
            'latitude' => 0,
            'longitude' => 0,
            'covered' => 1,
        ]);
        State::create([
            'name' => 'Lusaka',
            'country_id' => $country->id,
            'covered' => 1,
        ]);
        $branchUser = User::create([
            'name' => 'Lusaka Branch',
            'email' => 'branch@example.test',
            'password' => Hash::make('password'),
            'role' => 3,
            'verified' => true,
        ]);

        return Branch::create([
            'code' => 1,
            'user_id' => $branchUser->id,
            'name' => 'Lusaka Branch',
            'email' => 'lusaka@example.test',
            'address' => 'Lusaka, Zambia',
            'is_archived' => 0,
        ]);
    }
}
