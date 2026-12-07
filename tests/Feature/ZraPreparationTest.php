<?php

namespace Tests\Feature;

use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Services\InvoiceLedger;
use Modules\Zra\Services\DeviceSetup;
use Modules\Zra\Services\FiscalPreparation;
use Modules\Zra\Services\VsdcClient;
use Tests\TestCase;

class ZraPreparationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000001_create_zra_preparation_tables.php');
        if (!\Illuminate\Support\Facades\Schema::hasTable('zra_devices')) (new \CreateZraPreparationTables)->up();
        config(['zra.enabled' => false, 'zra.environment' => 'sandbox', 'zra.base_url' => 'https://vsdc.example.test', 'zra.timeout' => 30, 'zra.connect_timeout' => 5]);
        $this->admin = User::create(['name' => 'Fiscal Test', 'email' => 'fiscal@example.test', 'role' => User::ADMIN, 'password' => bcrypt('test')]);
        $this->invoice = app(InvoiceLedger::class)->createDraft([
            'request_key' => (string) Str::uuid(), 'client_id' => 1, 'branch_id' => 1, 'currency' => 'ZMW',
            'issue_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'customer_snapshot' => ['name' => 'Test Customer'], 'issuer_snapshot' => ['name' => 'NWC Test'],
            'items' => [['description' => 'Freight', 'quantity' => '1', 'unit_price' => '100', 'tax_percent' => '16']],
        ], $this->admin->id);
    }

    private function prepare(): int
    {
        app(InvoiceLedger::class)->issue($this->invoice, $this->admin->id);
        return app(FiscalPreparation::class)->invoice($this->invoice, (string) Str::uuid(), $this->admin);
    }

    private function acceptedFixture(): array
    {
        $id = $this->prepare();
        // Test fixture only; production acceptance has no public setter.
        DB::table('zra_documents')->where('id', $id)->update(['state' => 'accepted', 'sdc_id' => 'TEST-SDC', 'receipt_number' => '12']);
        $item = DB::table('billing_invoice_items')->where('invoice_id', $this->invoice)->value('id');
        return [$id, $item];
    }

    public function test_drafts_are_not_fiscal_sales(): void
    {
        $this->expectException(DomainException::class);
        app(FiscalPreparation::class)->invoice($this->invoice, (string) Str::uuid(), $this->admin);
    }

    public function test_preparation_is_encrypted_idempotent_and_does_not_mark_paid(): void
    {
        Http::fake();
        $id = $this->prepare();
        $same = app(FiscalPreparation::class)->invoice($this->invoice, (string) Str::uuid(), $this->admin);
        $this->assertSame($id, $same);
        $record = DB::table('zra_documents')->find($id);
        $this->assertStringNotContainsString('Test Customer', $record->snapshot);
        $this->assertSame('Test Customer', json_decode(app(FiscalPreparation::class)->snapshot($record)['invoice']['customer_snapshot'], true)['name']);
        $this->assertSame('prepared', $record->state);
        $this->assertSame('issued', DB::table('billing_invoices')->find($this->invoice)->status);
        $this->assertSame(0, DB::table('billing_payments')->count());
        $this->assertSame(1, DB::table('zra_document_events')->count());
        Http::assertNothingSent();
    }

    public function test_staff_without_fiscal_access_is_denied(): void
    {
        app(InvoiceLedger::class)->issue($this->invoice, $this->admin->id);
        $staff = User::create(['name' => 'Staff', 'email' => 'fiscal-staff@example.test', 'role' => User::STAFF, 'password' => bcrypt('test')]);
        $this->expectException(DomainException::class);
        app(FiscalPreparation::class)->invoice($this->invoice, (string) Str::uuid(), $staff);
    }

    public function test_partial_credits_sum_to_original_tax_and_cannot_exceed_it(): void
    {
        [$original, $item] = $this->acceptedFixture();
        $service = app(FiscalPreparation::class);
        $key = (string) Str::uuid();
        $id = $service->credit($original, [$item => 3333], 'Service adjustment', $key, $this->admin);
        $this->assertSame($id, $service->credit($original, [$item => 3333], 'Service adjustment', $key, $this->admin));
        $service->credit($original, [$item => 8267], 'Remaining adjustment', (string) Str::uuid(), $this->admin);
        $this->assertEquals(11600, DB::table('zra_documents')->where('kind', 'credit_note')->sum('total_minor'));
        $this->assertEquals(1600, DB::table('zra_documents')->where('kind', 'credit_note')->sum('tax_minor'));
        $this->assertEquals(11600, DB::table('billing_invoices')->find($this->invoice)->total_minor);
        $this->expectException(DomainException::class);
        $service->credit($original, [$item => 1], 'Excess adjustment', (string) Str::uuid(), $this->admin);
    }

    public function test_credit_requires_accepted_original(): void
    {
        $id = $this->prepare();
        $item = DB::table('billing_invoice_items')->where('invoice_id', $this->invoice)->value('id');
        $this->expectException(DomainException::class);
        app(FiscalPreparation::class)->credit($id, [$item => 100], 'Adjustment', (string) Str::uuid(), $this->admin);
    }

    public function test_credit_cancellation_preserves_later_tax_allocations(): void
    {
        [$original, $item] = $this->acceptedFixture();
        $service = app(FiscalPreparation::class);
        $first = $service->credit($original, [$item => 3], 'First adjustment', (string) Str::uuid(), $this->admin);
        $later = $service->credit($original, [$item => 1], 'Later adjustment', (string) Str::uuid(), $this->admin);
        $this->assertEquals(1, DB::table('zra_documents')->find($later)->tax_minor);
        try {
            $service->cancelCredit($first, $this->admin);
            $this->fail('Cancellation stranded the later tax allocation');
        } catch (DomainException $error) {
            $this->assertStringContainsString('later credit', $error->getMessage());
            $this->assertSame('prepared', DB::table('zra_documents')->find($first)->state);
        }
        $service->cancelCredit($later, $this->admin);
        $service->cancelCredit($first, $this->admin);
        $replacement = $service->credit($original, [$item => 11600], 'Full adjustment', (string) Str::uuid(), $this->admin);
        $this->assertEquals(1600, DB::table('zra_documents')->find($replacement)->tax_minor);
    }

    public function test_changed_credit_retry_is_rejected(): void
    {
        [$id, $item] = $this->acceptedFixture();
        $key = (string) Str::uuid();
        app(FiscalPreparation::class)->credit($id, [$item => 100], 'Adjustment', $key, $this->admin);
        $this->expectException(DomainException::class);
        app(FiscalPreparation::class)->credit($id, [$item => 101], 'Adjustment', $key, $this->admin);
    }

    public function test_disabled_transport_cannot_send(): void
    {
        Http::fake();
        try { app(VsdcClient::class)->request('codes', []); $this->fail('Disabled transport sent a request'); }
        catch (DomainException $error) { Http::assertNothingSent(); }
    }

    public function test_sales_writes_are_blocked_even_when_setup_is_enabled(): void
    {
        Http::fake();
        config(['zra.enabled' => true]);
        try { app(VsdcClient::class)->request('saveSales', []); $this->fail('Uncertified fiscal write was permitted'); }
        catch (DomainException $error) { Http::assertNothingSent(); }
    }

    private function device(): int
    {
        return DB::table('zra_devices')->insertGetId(['branch_id' => 1, 'environment' => 'sandbox', 'tpin' => '1000000000', 'bhf_id' => '000', 'serial_number' => 'TEST-DEVICE', 'state' => 'uninitialized', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_device_initialization_is_once_and_encrypted(): void
    {
        config(['zra.enabled' => true]);
        Http::fake(['*' => Http::response(['resultCd' => '000', 'data' => ['info' => ['sdcId' => 'TEST-SDC', 'secret' => 'private-test-key']]])]);
        $id = $this->device();
        app(DeviceSetup::class)->initialize($id, $this->admin);
        app(DeviceSetup::class)->initialize($id, $this->admin);
        Http::assertSentCount(1);
        $device = DB::table('zra_devices')->find($id);
        $this->assertSame('initialized', $device->state);
        $this->assertStringNotContainsString('private-test-key', $device->initialization);
        $this->assertDatabaseHas('zra_endpoint_checks', ['reference'=>'Device #'.$id, 'outcome'=>'succeeded', 'result_code'=>'000']);
        $this->assertStringNotContainsString('private-test-key', DB::table('zra_endpoint_checks')->value('response'));
    }

    public function test_lost_initialization_response_blocks_blind_retry(): void
    {
        config(['zra.enabled' => true]);
        Http::fake(['*' => Http::response('Bad gateway', 502)]);
        $id = $this->device();
        foreach ([1, 2] as $attempt) {
            try { app(DeviceSetup::class)->initialize($id, $this->admin); $this->fail('Uncertain device was accepted'); }
            catch (DomainException $error) { $this->assertSame('uncertain', DB::table('zra_devices')->find($id)->state); }
        }
        Http::assertSentCount(1);
        $this->assertDatabaseHas('zra_endpoint_checks', ['reference'=>'Device #'.$id, 'outcome'=>'failed', 'http_status'=>502]);
    }

    public function test_initialization_cannot_attach_another_tpin(): void
    {
        config(['zra.enabled' => true]);
        Http::fake(['*' => Http::response(['resultCd'=>'000', 'data'=>['info'=>[
            'sdcId'=>'OTHER-SDC', 'tin'=>'1000000001', 'bhfId'=>'000',
        ]]])]);
        $id = $this->device();
        try {
            app(DeviceSetup::class)->initialize($id, $this->admin);
            $this->fail('The response belongs to another taxpayer');
        } catch (DomainException $error) {
            $device = DB::table('zra_devices')->find($id);
            $this->assertSame('uncertain', $device->state);
            $this->assertNull($device->sdc_id);
        }
    }

    public function test_empty_success_response_cannot_replace_reference_data(): void
    {
        config(['zra.enabled' => true]);
        Http::fake(['*/selectCodes' => Http::response(['resultCd'=>'000', 'resultDt'=>'20261112110000', 'data'=>['clsList'=>[]]])]);
        $id = $this->device();
        DB::table('zra_devices')->where('id', $id)->update(['state'=>'initialized']);
        $this->expectException(DomainException::class);
        try {
            app(DeviceSetup::class)->synchronize($id, 'codes', $this->admin);
        } finally {
            $this->assertSame(0, DB::table('zra_reference_responses')->count());
        }
    }

    public function test_classification_baseline_follows_cursors_until_no_more_results(): void
    {
        config(['zra.enabled' => true]);
        $firstPage = array_map(static fn (int $id) => ['itemClsCd' => (string) $id, 'useYn' => 'Y'], range(10000000, 10000999));
        $secondPage = array_map(static fn (int $id) => ['itemClsCd' => (string) $id, 'useYn' => 'N'], range(10000999, 10001998));
        Http::fake(['*/selectItemsClass' => Http::sequence()
            ->push(['resultCd' => '000', 'resultDt' => '20240126000001', 'data' => ['itemClsList' => $firstPage]])
            ->push(['resultCd' => '000', 'resultDt' => '20240129000001', 'data' => ['itemClsList' => $secondPage]])
            ->push(['resultCd' => '001', 'resultDt' => '20261127120000', 'data' => null])]);
        $id = $this->device();
        DB::table('zra_devices')->where('id', $id)->update(['state' => 'initialized']);

        app(DeviceSetup::class)->synchronize($id, 'classifications', $this->admin);

        $requests = Http::recorded()->map(fn ($record) => $record[0]['lastReqDt'])->all();
        $this->assertSame(['20160523000000', '20240126000001', '20240129000001'], $requests);
        $this->assertSame(1, DB::table('zra_reference_responses')->count());
        $snapshot = DB::table('zra_reference_responses')->first();
        $this->assertSame('20240129000001', $snapshot->response_date);
        $items = json_decode($snapshot->response, true)['data']['itemClsList'];
        $this->assertCount(1999, $items);
        $this->assertSame('N', $items[999]['useYn']);
    }

    public function test_classification_cursor_that_does_not_advance_cannot_replace_existing_data(): void
    {
        config(['zra.enabled' => true]);
        $items = array_map(static fn (int $id) => ['itemClsCd' => (string) $id], range(10000000, 10000999));
        Http::fake(['*/selectItemsClass' => Http::response([
            'resultCd' => '000', 'resultDt' => '20160523000000', 'data' => ['itemClsList' => $items],
        ])]);
        $id = $this->device();
        DB::table('zra_devices')->where('id', $id)->update(['state' => 'initialized']);
        DB::table('zra_reference_responses')->insert([
            'device_id' => $id, 'dataset' => 'classifications', 'requested_since' => '20231215000000',
            'response_date' => '20261127120000', 'response' => '{}', 'created_at' => now(),
        ]);

        try {
            app(DeviceSetup::class)->synchronize($id, 'classifications', $this->admin);
            $this->fail('A stalled classification cursor published an incomplete snapshot.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('did not advance', $error->getMessage());
        }
        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('zra_reference_responses')->count());
        $this->assertSame('20261127120000', DB::table('zra_reference_responses')->value('response_date'));
    }

    public function test_reference_responses_are_retained(): void
    {
        config(['zra.enabled' => true]);
        Http::fake(['*' => Http::response(['resultCd' => '000', 'resultDt' => '20261112100000', 'data' => ['clsList' => [['cdCls' => '04', 'dtlList' => [['cd' => 'B', 'cdNm' => 'MTV']]]]]])]);
        $id = $this->device();
        DB::table('zra_devices')->where('id', $id)->update(['state' => 'initialized']);
        app(DeviceSetup::class)->synchronize($id, 'codes', $this->admin);
        $this->assertStringContainsString('MTV', DB::table('zra_reference_responses')->value('response'));
        Http::assertSent(fn ($request) => $request->url() === 'https://vsdc.example.test/code/selectCodes' && $request['bhfId'] === '000');
    }
}
