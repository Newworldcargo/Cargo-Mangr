<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Billing\Services\InvoiceLedger;
use Modules\Cargo\Entities\Branch;
use Modules\Zra\Services\FiscalPreparation;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ZraAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $staff;
    private int $branch;
    private int $otherBranch;

    protected function setUp(): void
    {
        parent::setUp();
        if (!Schema::hasTable('zra_devices')) {
            require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000001_create_zra_preparation_tables.php');
            (new \CreateZraPreparationTables)->up();
        }
        if (!Schema::hasTable('zra_submissions')) {
            require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000002_create_zra_submission_outbox.php');
            (new \CreateZraSubmissionOutbox)->up();
        }
        $this->app->register(\Modules\Zra\Providers\ZraServiceProvider::class);
        Route::getRoutes()->refreshNameLookups();
        config(['zra.enabled' => false, 'zra.environment' => 'sandbox']);
        DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        Http::fake();
        $this->admin = $this->user(User::ADMIN);
        $this->staff = $this->user(User::STAFF);
        $this->branch = Branch::create(['name' => 'Visible branch', 'email' => 'visible@example.test', 'code' => 771, 'user_id' => $this->staff->id, 'is_archived' => 0])->id;
        $this->otherBranch = Branch::create(['name' => 'Hidden branch', 'email' => 'hidden@example.test', 'code' => 772, 'user_id' => $this->admin->id, 'is_archived' => 0])->id;
        config(['zra.sandbox_branch_name' => 'Visible branch']);
    }

    private function user(int $role): User
    {
        return User::create(['name' => 'ZRA UI', 'email' => Str::uuid().'@example.test', 'role' => $role, 'password' => bcrypt('test')]);
    }

    private function grant(User $user, string $permission = 'manage-zra-documents'): void
    {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['permission_group_id' => DB::table('permission_groups')->value('id')]);
        $user->givePermissionTo($permission);
    }

    private function invoice(int $branch): int
    {
        $id = app(InvoiceLedger::class)->createDraft([
            'request_key' => (string) Str::uuid(), 'client_id' => 1, 'branch_id' => $branch, 'currency' => 'ZMW',
            'issue_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'customer_snapshot' => ['name' => 'Private customer'], 'issuer_snapshot' => ['name' => 'Test issuer'],
            'items' => [['description' => 'Freight', 'quantity' => '1', 'unit_price' => '100', 'tax_percent' => '16']],
        ], $this->admin->id);
        app(InvoiceLedger::class)->issue($id, $this->admin->id);
        return $id;
    }

    private function document(int $branch): int
    {
        return app(FiscalPreparation::class)->invoice($this->invoice($branch), (string) Str::uuid(), $this->admin);
    }

    public function test_guest_and_customer_are_rejected_on_every_route(): void
    {
        $paths = ['admin/zra', 'admin/zra/setup', 'admin/zra/documents/1'];
        $writes = ['admin/zra/documents/1/enqueue', 'admin/zra/documents/1/credits', 'admin/zra/documents/1/cancel-credit', 'admin/zra/prepare', 'admin/zra/devices', 'admin/zra/devices/1/initialize', 'admin/zra/devices/1/synchronize/codes', 'admin/zra/submissions/1/reconcile', 'admin/zra/submissions/1/retry'];
        foreach ($paths as $path) $this->get($path)->assertRedirect();
        foreach ($writes as $path) $this->post($path)->assertRedirect();
        $customer = $this->user(4);
        $this->grant($customer);
        $this->actingAs($customer);
        foreach ($paths as $path) $this->get($path)->assertForbidden();
        foreach ($writes as $path) $this->post($path)->assertForbidden();
    }

    public function test_staff_can_read_only_their_branch_and_cannot_operate_without_permission(): void
    {
        $this->actingAs($this->staff)->get('/admin/zra')->assertForbidden();
        $this->assertStringNotContainsString('Fiscal status', view('zra::components.settings_menu')->render());
        $this->grant($this->staff, 'view-zra-documents');
        $visible = $this->document($this->branch);
        $hidden = $this->document($this->otherBranch);
        $this->actingAs($this->staff)->get('/admin/zra')->assertOk()->assertSee('Visible branch')->assertDontSee('Hidden branch')
            ->assertViewHas('documents', fn ($rows) => $rows->pluck('id')->all() === [$visible])->assertDontSee('Prepare invoice');
        $this->get('/admin/zra?branch_id='.$this->otherBranch)->assertSessionHasErrors('branch_id');
        $this->post('/admin/zra/prepare')->assertForbidden();
        $this->post('/admin/zra/submissions/'.$hidden.'/retry')->assertForbidden();
        $this->get('/admin/zra/setup')->assertForbidden();
        $this->post('/admin/zra/devices')->assertForbidden();
        $this->assertStringNotContainsString('ZRA setup', view('zra::components.settings_menu')->render());
        $this->assertStringContainsString(route('zra.index'), view('zra::components.settings_menu')->render());
        $this->get('/admin/zra')->assertOk()->assertSee('Fiscal status');
        $this->actingAs($this->user(User::STAFF))->get('/admin/zra')->assertForbidden();
    }

    public function test_delegated_operations_are_branch_scoped_and_setup_is_admin_only(): void
    {
        $this->grant($this->staff);
        $own = $this->invoice($this->branch);
        $other = $this->invoice($this->otherBranch);
        $this->actingAs($this->staff)->post('/admin/zra/prepare', ['invoice_id' => $other, 'request_key' => (string) Str::uuid()])->assertNotFound();
        $this->post('/admin/zra/prepare', ['invoice_id' => $own, 'request_key' => (string) Str::uuid()])->assertRedirect(route('zra.index'));
        $this->assertDatabaseHas('zra_documents', ['invoice_id' => $own, 'state' => 'prepared']);
        $document = $this->document($this->otherBranch);
        $device = DB::table('zra_devices')->insertGetId($this->deviceData($this->otherBranch) + ['state' => 'uninitialized']);
        $submission = DB::table('zra_submissions')->insertGetId(['document_id' => $document, 'device_id' => $device, 'environment' => 'sandbox', 'state' => 'pending', 'payload' => 'encrypted'] + $this->submissionDefaults());
        foreach (['retry', 'reconcile'] as $action) $this->post('/admin/zra/submissions/'.$submission.'/'.$action)->assertNotFound();
        foreach (['initialize', 'synchronize/codes', 'synchronize/classifications'] as $action) $this->post('/admin/zra/devices/'.$device.'/'.$action)->assertForbidden();
        $this->get('/admin/zra/setup')->assertForbidden();
        Http::assertNothingSent();
    }

    private function submissionDefaults(): array
    {
        return ['created_by' => $this->admin->id, 'cis_invoice_number' => (string) Str::uuid(),
            'endpoint' => 'https://vsdc.example.test', 'payload_hash' => str_repeat('a', 64),
            'options_hash' => str_repeat('b', 64), 'queued_at' => now()];
    }

    private function deviceData(int $branch): array
    {
        return ['branch_id' => $branch, 'environment' => 'sandbox', 'tpin' => '1000000000', 'bhf_id' => '000', 'serial_number' => 'TEST-DEVICE'];
    }

    public function test_admin_setup_only_stores_uninitialized_sandbox_and_never_enables_transport(): void
    {
        $this->actingAs($this->admin)->get('/admin/zra/setup')->assertOk()->assertDontSee('name="base_url"', false);
        $this->post('/admin/zra/devices', $this->deviceData($this->otherBranch))->assertSessionHasErrors('branch_id');
        $this->post('/admin/zra/devices', array_replace($this->deviceData($this->branch), ['environment' => 'production']))->assertSessionHasErrors('environment');
        $this->post('/admin/zra/devices', $this->deviceData($this->branch) + ['state' => 'initialized', 'base_url' => 'https://untrusted.test'])->assertSessionHasErrors(['state', 'base_url']);
        $this->post('/admin/zra/devices', $this->deviceData($this->branch))->assertRedirect(route('zra.setup'));
        $this->assertDatabaseHas('zra_devices', ['branch_id' => $this->branch, 'environment' => 'sandbox', 'state' => 'uninitialized', 'initialization' => null]);
        $device = DB::table('zra_devices')->value('id');
        $this->get('/admin/zra/setup')->assertOk()->assertSee('Visible branch')->assertSee('TEST-DEVICE')
            ->assertSee('Awaiting sync')->assertDontSee('Save uninitialized device');
        $this->post('/admin/zra/devices/'.$device.'/initialize')->assertSessionHasErrors('zra');
        $this->assertFalse(config('zra.enabled'));
        Http::assertNothingSent();
        $this->assertStringContainsString(route('zra.setup'), view('zra::components.settings_menu')->render());
    }

    public function test_dashboard_and_receipt_only_render_safe_accepted_metadata(): void
    {
        $id = $this->document($this->branch);
        DB::table('zra_documents')->where('id', $id)->update(['sdc_id' => 'SAFE-SDC', 'receipt_number' => 'SAFE-RECEIPT', 'snapshot' => 'SECRET-SNAPSHOT', 'fiscal_response' => 'SECRET-RESPONSE']);
        $device = DB::table('zra_devices')->insertGetId($this->deviceData($this->branch) + ['state' => 'uninitialized']);
        DB::table('zra_submissions')->insert(['document_id' => $id, 'device_id' => $device, 'environment' => 'sandbox', 'state' => 'uncertain', 'payload' => 'SECRET-PAYLOAD', 'response' => 'SECRET-TRANSPORT', 'last_error' => 'SECRET-ERROR'] + $this->submissionDefaults());
        $response = $this->actingAs($this->admin)->get('/admin/zra')->assertOk()->assertSee('Needs attention')->assertDontSee('SAFE-RECEIPT');
        foreach (['SECRET-SNAPSHOT', 'SECRET-RESPONSE', 'SECRET-PAYLOAD', 'SECRET-TRANSPORT', 'SECRET-ERROR', 'Private customer'] as $secret) $response->assertDontSee($secret);
        $document = DB::table('zra_documents')->find($id);
        $this->assertStringNotContainsString('SAFE-RECEIPT', view('zra::partials.fiscal_metadata', ['fiscalDocument' => $document])->render());
        $document->state = 'accepted'; $document->sdc_id = '<script>alert(1)</script>';
        $html = view('zra::partials.fiscal_metadata', ['fiscalDocument' => $document])->render();
        $this->assertStringContainsString('SAFE-RECEIPT', $html);
        $this->assertStringNotContainsString('<script>', $html);
        DB::table('zra_documents')->where('id', $id)->update(['state' => 'accepted']);
        $this->get('/admin/zra')->assertOk()->assertSee('Accepted')->assertSee('SAFE-RECEIPT');
    }

    public function test_import_shipment_receipt_uses_collection_branch_for_fiscal_lookup(): void
    {
        $shipment = DB::table('shipments')->insertGetId([
            'code'=>'TEST-IMPORT', 'branch_id'=>$this->otherBranch, 'status_id'=>1, 'type'=>1,
            'shipping_date'=>'2026-11-27', 'client_id'=>1, 'client_phone'=>'260970000000',
            'from_country_id'=>1, 'from_state_id'=>1, 'to_country_id'=>1, 'to_state_id'=>1,
        ]);
        DB::table('transxns')->insert([
            'shipment_id'=>$shipment, 'collection_branch_id'=>$this->branch, 'cashier_user_id'=>$this->admin->id,
            'receipt_number'=>'REC-999999', 'total'=>'819.28', 'status'=>'completed', 'currency'=>'ZMW',
        ]);
        DB::table('shipment_payment_receipts')->insert([
            'shipment_id'=>$shipment, 'collection_branch_id'=>$this->branch, 'user_id'=>$this->admin->id,
            'receipt_number'=>'REC-999999-1', 'method_of_payment'=>'cash', 'amount'=>'819.28',
            'status'=>'active', 'currency'=>'ZMW', 'refunded'=>false,
        ]);
        $this->grant($this->staff);
        $this->actingAs($this->staff)->get('/admin/zra?search=rec-999999-1')->assertOk()
            ->assertSee('TEST-IMPORT')->assertSee('Visible branch')->assertSee('Payment received ZMW 819.28')
            ->assertSee('This shipment receipt has no Sales invoice link for ZRA submission.');
        $this->get('/admin/zra?search=REC-999999')->assertOk()->assertSee('Bill total ZMW 819.28');
        DB::table('shipment_payment_receipts')->update(['collection_branch_id'=>$this->otherBranch]);
        $this->get('/admin/zra?search=REC-999999-1')->assertOk()->assertDontSee('TEST-IMPORT')
            ->assertSee('No shipment receipt matched in the selected collection branches.');
        $this->assertDatabaseCount('zra_submissions', 0);
        Http::assertNothingSent();
    }

    public function test_enabled_sandbox_preparation_captures_only_local_currency_invoices_for_the_configured_branch(): void
    {
        config(['zra.capture_enabled'=>true, 'zra.enabled'=>false, 'zra.submissions_enabled'=>false]);
        $lusakaInvoice = $this->invoice($this->branch);
        $otherInvoice = $this->invoice($this->otherBranch);
        $ledger = app(InvoiceLedger::class);
        $usdInvoice = $ledger->createDraft([
            'request_key'=>(string) Str::uuid(), 'client_id'=>1, 'branch_id'=>$this->branch, 'currency'=>'USD',
            'issue_date'=>'2026-11-12', 'due_date'=>'2026-11-30', 'customer_snapshot'=>['name'=>'Test customer'],
            'issuer_snapshot'=>['name'=>'Test issuer'], 'items'=>[['description'=>'Freight', 'quantity'=>'1', 'unit_price'=>'100']],
        ], $this->admin->id);
        $ledger->issue($usdInvoice, $this->admin->id);

        $this->assertDatabaseHas('zra_documents', ['invoice_id'=>$lusakaInvoice, 'state'=>'prepared', 'environment'=>'sandbox']);
        $this->assertDatabaseMissing('zra_documents', ['invoice_id'=>$otherInvoice]);
        $this->assertDatabaseMissing('zra_documents', ['invoice_id'=>$usdInvoice]);
        $this->assertDatabaseHas('billing_invoices', ['id'=>$otherInvoice, 'status'=>'issued']);
        $this->assertDatabaseHas('billing_invoices', ['id'=>$usdInvoice, 'status'=>'issued']);
        $this->assertDatabaseCount('zra_submissions', 0);
        Http::assertNothingSent();
    }
    private function mappingFixture(): array
    {
        $id = $this->document($this->branch);
        $device = DB::table('zra_devices')->insertGetId($this->deviceData($this->branch) + ['state' => 'initialized', 'sdc_id' => 'TEST-SDC']);
        $classes = [];
        foreach (['04' => ['Tax', array_keys(\Modules\Zra\Services\ReferenceCatalog::TAX_FIELDS)], '17' => ['Packaging', ['NT']], '10' => ['Quantity', ['U']], '33' => ['Currency', ['ZMW']],
            '01' => ['Payment Method', ['01']], '02' => ['Transaction Type', ['N']], '03' => ['Sales Receipt Type', ['S', 'R']], '05' => ['Transaction Progress', ['02', '05']], '06' => ['Credit Note Reason', ['01']]] as $class => [$name, $codes]) {
            $classes[] = ['cdCls' => (string) $class, 'cdClsNm' => $name, 'dtlList' => array_map(fn ($code) => ['cd' => $code, 'cdNm' => 'Label '.$code, 'userDfnNm1' => $code === 'A' ? '16' : '0'], $codes)];
        }
        foreach (['codes' => ['clsList' => $classes], 'classifications' => ['itemClsList' => [['itemClsCd' => '1234567890', 'itemClsNm' => 'Freight services', 'itemClsLvl' => 4, 'useYn' => 'Y', 'taxTyCd' => 'A']]]] as $dataset => $data) {
            DB::table('zra_reference_responses')->insert(['device_id' => $device, 'dataset' => $dataset, 'requested_since' => '20231215000000', 'response_date' => '20261112100000', 'response' => json_encode(['resultCd' => '000', 'resultDt' => '20261112100000', 'data' => $data]), 'created_at' => now()]);
        }
        $invoice = DB::table('zra_documents')->where('id', $id)->value('invoice_id');
        $line = DB::table('billing_invoice_items')->where('invoice_id', $invoice)->value('id');
        $options = ['device_id' => $device, 'pmtTyCd' => '01', 'items' => [$line => ['itemCd' => 'SERVICE-1', 'itemClsCd' => '1234567890', 'pkgUnitCd' => 'NT', 'qtyUnitCd' => 'U', 'vatCatCd' => 'A', 'registeredService' => '1']]];
        return [$id, $line, $options];
    }

    public function test_evidence_is_readable_scoped_and_never_exposes_exchange_bodies(): void
    {
        $id = $this->document($this->branch);
        $device = DB::table('zra_devices')->insertGetId($this->deviceData($this->branch) + ['state'=>'uninitialized']);
        $submission = DB::table('zra_submissions')->insertGetId(['document_id'=>$id, 'device_id'=>$device,
            'environment'=>'sandbox', 'state'=>'blocked', 'payload'=>'PRIVATE-REQUEST'] + $this->submissionDefaults());
        DB::table('zra_documents')->where('id',$id)->update(['state'=>'blocked']);
        DB::table('zra_submission_evidence')->insert(['submission_id'=>$submission,'actor_id'=>$this->admin->id,
            'attempt'=>1,'operation'=>'send','outcome'=>'unconfirmed','request'=>'PRIVATE-EVIDENCE-REQUEST',
            'response'=>'PRIVATE-EVIDENCE-RESPONSE','http_status'=>503,'result_code'=>'999',
            'message'=>'Confirmation not received.','started_at'=>now(),'finished_at'=>now()]);
        DB::table('zra_submission_evidence')->insert(['submission_id'=>$submission,'actor_id'=>$this->admin->id,
            'attempt'=>1,'operation'=>'lookup','outcome'=>'not_found','http_status'=>200,'result_code'=>'001',
            'request_hash'=>str_repeat('c', 64),'started_at'=>now(),'finished_at'=>now()]);
        $this->actingAs($this->admin)->get('/admin/zra/documents/'.$id)->assertOk()
            ->assertSee('Submission history')->assertSee('Endpoint details')
            ->assertSee('POST /trnsSales/saveSales')->assertSee('POST /trnsSales/selectInvoice')
            ->assertSee(str_repeat('c', 64))->assertSee('HTTP 503')->assertSee('Result 999')
            ->assertDontSee('PRIVATE-EVIDENCE-REQUEST')->assertDontSee('PRIVATE-EVIDENCE-RESPONSE');
        $this->get('/admin/zra?status=attention')->assertOk()->assertSee('Not sent. Review setup before retrying.');
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertDontSee('Retry submission');
        config(['zra.enabled'=>true, 'zra.submissions_enabled'=>true]);
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Retry submission')->assertDontSee('Reconcile status');
        $this->get('/admin/zra?status=accepted')->assertOk()->assertDontSee('Not sent. Review setup before retrying.');
        $this->grant($this->staff);
        $this->actingAs($this->staff)->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Submission history');
        DB::table('zra_documents')->where('id', $id)->update(['kind'=>'credit_note']);
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertDontSee('Retry submission');
        $this->get('/admin/zra?status=attention')->assertOk()->assertDontSee('Retry submission');
        $this->grant($this->staff, 'approve-zra-credit-notes');
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Retry submission');
        DB::table('zra_documents')->where('id', $id)->update(['snapshot'=>'PRIVATE-CORRUPT-SNAPSHOT']);
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Saved document details could not be verified')
            ->assertSee('POST /trnsSales/saveSales')->assertDontSee('PRIVATE-CORRUPT-SNAPSHOT');
        DB::table('zra_documents')->where('id',$id)->update(['branch_id'=>$this->otherBranch]);
        $this->get('/admin/zra/documents/'.$id)->assertNotFound();
    }

    public function test_evidence_index_shows_successes_and_failures_with_branch_scope(): void
    {
        foreach ([
            [$this->branch, 'SANDBOX-ACCEPTED', 'accepted', '000'],
            [$this->branch, 'SANDBOX-REJECTED', 'rejected', '910'],
            [$this->otherBranch, 'PRIVATE-FOREIGN-BRANCH', 'accepted', '000'],
        ] as [$branch, $reference, $outcome, $code]) {
            DB::table('zra_endpoint_checks')->insert(['branch_id'=>$branch, 'environment'=>'sandbox', 'origin'=>'sandbox_test',
                'reference'=>$reference, 'endpoint'=>'POST /trnsSales/saveSales', 'outcome'=>$outcome, 'http_status'=>200,
                'result_code'=>$code, 'response'=>'PRIVATE-RESPONSE-BODY', 'started_at'=>now(), 'finished_at'=>now()]);
        }
        $this->grant($this->staff);
        $this->actingAs($this->staff)->get('/admin/zra/evidence')->assertOk()
            ->assertSee('SANDBOX-ACCEPTED')->assertSee('SANDBOX-REJECTED')->assertSee('Isolated sandbox test')
            ->assertDontSee('PRIVATE-FOREIGN-BRANCH')->assertDontSee('PRIVATE-RESPONSE-BODY');
        $this->get('/admin/zra/evidence?outcome=successful')->assertOk()->assertSee('SANDBOX-ACCEPTED')->assertDontSee('SANDBOX-REJECTED');
        $this->get('/admin/zra/evidence?outcome=attention')->assertOk()->assertSee('SANDBOX-REJECTED')->assertDontSee('SANDBOX-ACCEPTED');
    }

    public function test_real_mapping_form_queues_once_and_recovery_uses_workflow(): void
    {
        [$id, $line, $options] = $this->mappingFixture();
        $this->actingAs($this->admin)->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Sandbox submission is not available yet')->assertDontSee('Queue sandbox submission');
        config(['zra.enabled' => true, 'zra.submissions_enabled' => true, 'zra.base_url' => 'https://vsdc.example.test']);
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Service already registered with ZRA')->assertSee('Freight services')->assertSee('Queue sandbox submission');
        $this->post('/admin/zra/documents/'.$id.'/enqueue', $options)->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $this->post('/admin/zra/documents/'.$id.'/enqueue', $options)->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $this->assertSame(1, DB::table('zra_submissions')->count());
        $submission = DB::table('zra_submissions')->first();
        $this->assertSame('queued', $submission->state);
        $this->assertStringNotContainsString('SERVICE-1', $submission->payload);
        Http::assertNothingSent();
        DB::table('zra_submissions')->where('id', $submission->id)->update(['state' => 'uncertain', 'sent_at' => now()->subMinutes(10)]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response(['resultCd' => '930'])]);
        $this->post('/admin/zra/submissions/'.$submission->id.'/reconcile')->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $this->assertDatabaseHas('zra_submissions', ['id' => $submission->id, 'state' => 'retryable']);
        $this->post('/admin/zra/submissions/'.$submission->id.'/retry')->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $this->assertDatabaseHas('zra_submissions', ['id' => $submission->id, 'state' => 'queued']);
    }

    public function test_mapping_operations_reject_foreign_branches_missing_ack_and_production(): void
    {
        [$id, $line, $options] = $this->mappingFixture();
        $this->grant($this->staff);
        $other = $this->document($this->otherBranch);
        $this->actingAs($this->staff)->get('/admin/zra/documents/'.$other)->assertNotFound();
        foreach (['enqueue', 'credits', 'cancel-credit'] as $action) $this->post('/admin/zra/documents/'.$other.'/'.$action, $options)->assertNotFound();
        unset($options['items'][$line]['registeredService']);
        $this->post('/admin/zra/documents/'.$id.'/enqueue', $options)->assertSessionHasErrors('items.'.$line.'.registeredService');
        $options['items'][$line]['registeredService'] = '1';
        config(['zra.enabled' => true, 'zra.submissions_enabled' => true, 'zra.environment' => 'production']);
        DB::table('zra_documents')->where('id', $id)->update(['environment' => 'production']);
        $this->post('/admin/zra/documents/'.$id.'/enqueue', $options)->assertSessionHasErrors('zra');
        $this->assertSame(0, DB::table('zra_submissions')->count());
        Http::assertNothingSent();
    }

    public function test_credit_draft_requires_accepted_original_and_can_be_cancelled_by_delegate(): void
    {
        [$id, $line, $options] = $this->mappingFixture();
        $this->grant($this->staff);
        $data = ['line_amounts' => [$line => '116.00'], 'reason' => 'Service adjustment', 'request_key' => (string) Str::uuid()];
        $this->actingAs($this->staff)->post('/admin/zra/documents/'.$id.'/credits', array_replace($data, ['line_amounts' => [$line => '1.001']]))->assertSessionHasErrors('line_amounts.'.$line);
        $this->post('/admin/zra/documents/'.$id.'/credits', $data)->assertSessionHasErrors('zra');
        DB::table('zra_documents')->where('id', $id)->update(['state' => 'accepted', 'sdc_id' => 'TEST-SDC', 'receipt_number' => '123']);
        $this->get('/admin/zra/documents/'.$id)->assertOk()->assertSee('Prepare credit draft');
        $this->post('/admin/zra/documents/'.$id.'/credits', $data)->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $credit = DB::table('zra_documents')->where('kind', 'credit_note')->first();
        $this->assertSame(11600, $credit->total_minor);
        $this->assertSame(1600, $credit->tax_minor);
        $this->get('/admin/zra/documents/'.$credit->id)->assertOk()->assertSee('Cancel credit draft')->assertSee('approval permission')->assertSee('Sandbox — not a tax invoice')->assertSee('window.print()', false);
        $this->post('/admin/zra/documents/'.$credit->id.'/enqueue', $options)->assertForbidden();
        $this->post('/admin/zra/documents/'.$credit->id.'/cancel-credit')->assertSessionHasNoErrors()->assertRedirect(route('zra.index'));
        $this->assertDatabaseHas('zra_documents', ['id' => $credit->id, 'state' => 'cancelled']);
        $this->assertDatabaseHas('billing_invoices', ['id' => $credit->invoice_id, 'status' => 'issued', 'total_minor' => 11600]);
    }

    public function test_environment_scope_and_provider_settings_hook(): void
    {
        $id = $this->document($this->branch);
        $invoice = DB::table('zra_documents')->where('id', $id)->value('invoice_id');
        $this->actingAs($this->admin)->get('/admin/zra')->assertOk()->assertViewHas('documents', fn ($rows) => $rows->pluck('id')->contains($id));
        config(['zra.environment' => 'production']);
        $this->get('/admin/zra')->assertOk()->assertViewHas('documents', fn ($rows) => $rows->isEmpty())
            ->assertViewHas('invoices', fn ($rows) => $rows->pluck('id')->contains($invoice));
        $this->get('/admin/zra/documents/'.$id)->assertNotFound();
        $hooks = collect(app('hook')->get('aside_menu_settings'))->map(fn ($view) => $view->name());
        $this->assertTrue($hooks->contains('zra::components.settings_menu'));
    }

}
