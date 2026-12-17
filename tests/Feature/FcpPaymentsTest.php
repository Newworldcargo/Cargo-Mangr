<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\User;
use Modules\Cargo\Entities\Branch;
use Modules\Fcp\Services\FcpLedger;
class FcpPaymentsTest extends TestCase
{
    use RefreshDatabase;
    private $actor; private $branch;
    public function createApplication()
    {
        $app=parent::createApplication();
        $app->register(\Modules\Fcp\Providers\FcpServiceProvider::class);
        $app['router']->getRoutes()->refreshNameLookups();
        $app['router']->getRoutes()->refreshActionLookups();
        return $app;
    }
    protected function setUp(): void
    {
        parent::setUp();
        $this->actor=User::create(['name'=>'FCP Admin','email'=>'fcp@test.example','password'=>bcrypt('test'),'role'=>User::ADMIN]);
        $this->actor->givePermissionTo('edit-handling-fee-fcp');
        $this->actingAs($this->actor);
        $this->branch=Branch::create(['name'=>'FCP Lusaka','code'=>1,'email'=>'fcp-branch@test.example','user_id'=>$this->actor->id,'is_archived'=>0]);
        DB::table('currencies')->where('code','USD')->update(['status'=>1,'default'=>1]);
    }
    private function data(array $extra=[]): array { return array_merge(['request_key'=>(string)Str::uuid(),'branch_id'=>$this->branch->id,'client_name'=>'Example client','supplier_name'=>'Example supplier','supplier_phone'=>'+8613800138000','route'=>'China','currency'=>'USD','supplier_currency'=>'USD','expected_rate'=>'1','amount'=>'1000.00','settings_version'=>1],$extra); }
    private function createRecord(array $extra=[]): int { $this->post('/fcp',$this->data($extra))->assertSessionHasNoErrors()->assertRedirect(); return DB::table('fcp_transactions')->max('id'); }
    public function test_exact_fee_rounding_and_limits()
    {
        $ledger=app(FcpLedger::class);
        $this->assertSame('1020.00',$ledger->calculate('1000',200)['total_funds']);
        $this->assertSame('0.01',$ledger->calculate('0.25',200)['handling_fee']);
        $this->assertSame('0.00',$ledger->calculate('0.01',200)['handling_fee']);
        $this->assertSame('19999999999.98',$ledger->calculate('9999999999.99',10000)['total_funds']);
    }

    public function test_new_transaction_numbers_start_at_lun5578_and_retries_keep_the_original()
    {
        $first = $this->data();
        $this->post('/fcp', $first)->assertRedirect('/fcp/1');
        $this->post('/fcp', $first)->assertRedirect('/fcp/1');
        $this->post('/fcp', $this->data(['amount' => '0']))->assertSessionHasErrors('amount');
        $this->post('/fcp', $this->data())->assertRedirect('/fcp/2');
        $this->assertDatabaseHas('fcp_transactions', ['id' => 1, 'transaction_number' => 'LUN5578']);
        $this->assertDatabaseHas('fcp_transactions', ['id' => 2, 'transaction_number' => 'LUN5579']);
        $this->get('/fcp?q=lun5579')->assertOk()->assertSee('LUN5579')->assertDontSee('LUN5578');
        $this->get('/fcp/1')->assertOk()->assertSee('LUN5578');
    }

    public function test_pending_transaction_can_be_edited_and_deleted_with_audit_history()
    {
        DB::table('currencies')->updateOrInsert(['code'=>'ZMW'], ['name'=>'Zambian kwacha', 'status'=>1]);
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates'=>json_encode(['ZMW'=>'25'])]);
        $id = $this->createRecord(['currency'=>'ZMW','expected_rate'=>'0.04','amount'=>'2500']);
        $this->get('/fcp')->assertOk()->assertSee("/fcp/$id/edit")->assertSee('Confirm deletion');
        $this->get("/fcp/$id/edit")->assertOk()->assertSee('Example supplier');
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates'=>json_encode(['ZMW'=>'20']), 'version'=>2]);
        $input = ['version'=>1,'settings_version'=>1,'client_name'=>'Example client','supplier_name'=>'Corrected supplier',
            'route'=>'China','currency'=>'ZMW','supplier_currency'=>'USD','amount_basis'=>'send','principal'=>'5000',
            'reason'=>'Corrected original entry'];
        $this->patch("/fcp/$id", $input)->assertSessionHasNoErrors()->assertRedirect("/fcp/$id");
        $this->assertDatabaseHas('fcp_transactions', ['id'=>$id,'version'=>2,'transaction_number'=>'LUN5578',
            'supplier_name'=>'Corrected supplier','amount'=>'5000','supplier_amount'=>'200','total_funds'=>'5100']);
        $this->assertDatabaseHas('fcp_events', ['transaction_id'=>$id,'event'=>'edited']);
        $this->deleteJson("/fcp/$id", ['version'=>1,'reason'=>'Duplicate entry'])->assertUnprocessable();
        $this->delete("/fcp/$id", ['version'=>2,'reason'=>'Duplicate entry'])->assertRedirect('/fcp');
        $this->assertDatabaseHas('fcp_transactions', ['id'=>$id,'version'=>3,'status'=>'deleted']);
        $this->assertDatabaseHas('fcp_events', ['transaction_id'=>$id,'event'=>'deleted']);
        $this->get('/fcp')->assertOk()->assertDontSee('LUN5578');
        $this->get("/fcp/$id")->assertNotFound();
        $this->get("/fcp/$id/receipt/2/image")->assertNotFound();
        $this->createRecord(['settings_version'=>2]);
        $this->assertDatabaseHas('fcp_transactions', ['transaction_number'=>'LUN5579','status'=>'pending']);
    }

    public function test_funding_and_supplier_confirmation_protect_payment_terms_and_deletion()
    {
        $funded = $this->createRecord();
        DB::table('fcp_transactions')->where('id', $funded)->update(['funded_at'=>now()]);
        $this->deleteJson("/fcp/$funded", ['version'=>1,'reason'=>'Attempt removal'])->assertUnprocessable();
        $this->patchJson("/fcp/$funded", ['version'=>1,'reason'=>'Attempt repricing','principal'=>'50'])->assertUnprocessable();
        $this->patch("/fcp/$funded", ['version'=>1,'reason'=>'Add invoice number','invoice_reference'=>'INV-CORRECTION'])
            ->assertRedirect("/fcp/$funded");
        $this->assertDatabaseHas('fcp_transactions', ['id'=>$funded,'invoice_reference'=>'INV-CORRECTION','total_funds'=>'1020','status'=>'pending']);

        $paid = $this->createRecord();
        $this->post("/fcp/$paid/paid", ['version'=>1,'confirmed'=>1,'received_at'=>now()->format('Y-m-d\TH:i'),
            'payment_reference'=>'BANK-100'])->assertRedirect();
        $this->deleteJson("/fcp/$paid", ['version'=>2,'reason'=>'Attempt removal'])->assertUnprocessable();
        $this->post("/fcp/$paid/reopen", ['version'=>2,'reason'=>'Correct confirmation'])->assertRedirect();
        $this->deleteJson("/fcp/$paid", ['version'=>3,'reason'=>'Attempt removal'])->assertUnprocessable();
    }
    public function test_pages_idempotency_and_server_owned_totals()
    {
        $data=$this->data(['handling_fee'=>'0','total_funds'=>'1']);
        $this->post('/fcp',$data)->assertSessionHasNoErrors(); $this->post('/fcp',$data)->assertSessionHasNoErrors();
        $this->postJson('/fcp',array_merge($data,['amount'=>'2000']))->assertUnprocessable();
        $this->assertDatabaseCount('fcp_transactions',1); $this->assertDatabaseHas('fcp_transactions',['amount'=>'1000','handling_fee'=>'20','total_funds'=>'1020']);
        $this->get('/fcp')->assertOk()->assertSee('Example client'); $this->get('/fcp/create')->assertOk()->assertSee('Total to collect'); $this->get('/fcp/1')->assertOk()->assertSee('Confirm supplier receipt');
    }
    public function test_staff_fee_override_requires_permission_and_reason_and_is_replay_safe(): void
    {
        $staff = User::create(['name' => 'FCP Staff', 'email' => 'fcp-create-staff@test.example',
            'password' => bcrypt('test'), 'role' => User::STAFF]);
        $this->branch->update(['user_id' => $staff->id]);
        $staff->givePermissionTo(['view-fcp', 'create-fcp']);
        $this->actingAs($staff);
        $data = $this->data(['fee_percent' => '1.50', 'fee_reason' => 'Agreed handling fee']);

        $this->get('/fcp/create')->assertOk()->assertDontSee('name="fee_percent"', false);
        $this->postJson('/fcp', $data)->assertForbidden();
        $staff->givePermissionTo('edit-handling-fee-fcp');
        $this->get('/fcp/create')->assertOk()->assertSee('name="fee_percent"', false);
        $this->postJson('/fcp', array_replace($data, ['fee_reason' => '']))->assertUnprocessable()
            ->assertJsonValidationErrors('fee_reason');
        $this->postJson('/fcp', array_replace($data, ['fee_percent' => '100.01']))->assertUnprocessable()
            ->assertJsonValidationErrors('fee_percent');

        $this->post('/fcp', $data)->assertRedirect('/fcp/1');
        $this->post('/fcp', array_replace($data, ['fee_percent' => '1.5']))->assertRedirect('/fcp/1');
        $this->postJson('/fcp', array_replace($data, ['fee_percent' => '0']))->assertUnprocessable()
            ->assertJsonValidationErrors('fee_percent');
        $this->postJson('/fcp', array_diff_key($data, array_flip(['fee_percent', 'fee_reason'])))
            ->assertUnprocessable()->assertJsonValidationErrors('fee_percent');
        $this->assertDatabaseCount('fcp_transactions', 1);
        $this->assertDatabaseHas('fcp_transactions', ['id' => 1, 'fee_bps' => 150, 'handling_fee' => 15,
            'total_funds' => 1015, 'supplier_amount' => 1000]);
        $audit = json_decode(DB::table('fcp_events')->where('transaction_id', 1)->where('event', 'created')->value('details'), true);
        $this->assertSame(['default_bps' => 200, 'applied_bps' => 150, 'reason' => 'Agreed handling fee'], $audit['fee_override']);
        $this->get('/fcp/1')->assertOk()->assertSee('Agreed handling fee');

        $this->createRecord(['fee_percent' => '0', 'fee_reason' => 'Approved fee waiver']);
        $this->assertDatabaseHas('fcp_transactions', ['id' => 2, 'fee_bps' => 0, 'handling_fee' => 0, 'total_funds' => 1000]);
        $this->createRecord();
        $this->assertDatabaseHas('fcp_transactions', ['id' => 3, 'fee_bps' => 200, 'total_funds' => 1020]);
        $this->assertDatabaseHas('fcp_settings', ['id' => 1, 'fee_bps' => 200, 'version' => 1]);
    }

    public function test_top_admin_requires_explicit_permission_to_edit_transaction_fees(): void
    {
        $id = $this->createRecord();
        $this->actor->revokePermissionTo('edit-handling-fee-fcp');
        $fee = ['fee_percent' => '1.50', 'reason' => 'Agreed handling fee'];

        $this->get('/fcp/create')->assertOk()->assertDontSee('name="fee_percent"', false);
        $this->get("/fcp/$id")->assertOk()->assertDontSee('Adjust handling fee');
        $this->postJson('/fcp', $this->data(['fee_percent' => $fee['fee_percent'], 'fee_reason' => $fee['reason']]))
            ->assertForbidden();
        $this->postJson("/fcp/$id/fee", $fee + ['version' => 1])->assertForbidden();

        $this->actor->givePermissionTo('edit-handling-fee-fcp');
        $this->get("/fcp/$id")->assertOk()->assertSee('Adjust handling fee');
        $this->post("/fcp/$id/fee", $fee + ['version' => 1])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fcp_transactions', ['id' => $id, 'fee_bps' => 150, 'total_funds' => 1015]);
    }

    public function test_paid_requires_confirmation_and_keeps_history_when_reopened()
    {
        $id=$this->createRecord();
        $data=['version'=>1,'confirmed'=>1,'received_at'=>now()->format('Y-m-d\TH:i'),'payment_reference'=>'BANK-100'];
        $this->postJson("/fcp/$id/paid",array_merge($data,['confirmed'=>0]))->assertUnprocessable();
        $this->post("/fcp/$id/paid",$data)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'status'=>'paid','paid_by'=>$this->actor->id]);
        $this->postJson("/fcp/$id/fee",['version'=>2,'fee_percent'=>3,'reason'=>'Change request'])->assertUnprocessable();
        $this->postJson("/fcp/$id/paid",$data)->assertUnprocessable();
        $this->assertSame(1,DB::table('fcp_events')->where('event','supplier_received')->count());
        $this->post("/fcp/$id/reopen",['version'=>2,'reason'=>'Incorrect confirmation'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'status'=>'pending','payment_reference'=>null]);
        $this->assertStringContainsString('BANK-100',DB::table('fcp_events')->where('event','reopened')->value('details'));
    }
    public function test_supervisor_fee_snapshot_and_stale_settings()
    {
        $id=$this->createRecord();
        $this->post("/fcp/$id/fee",['version'=>1,'fee_percent'=>'1.50','reason'=>'Approved discount'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'handling_fee'=>15,'total_funds'=>1015]);
        $this->postJson("/fcp/$id/fee",['version'=>1,'fee_percent'=>5,'reason'=>'Old screen'])->assertUnprocessable();
        $this->post('/fcp/settings',['version'=>1,'fee_percent'=>3,'reason'=>'Updated policy'])->assertSessionHasNoErrors();
        $this->postJson('/fcp',$this->data())->assertUnprocessable();
        $this->createRecord(['settings_version'=>2]);
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'handling_fee'=>15]);
        $this->assertDatabaseHas('fcp_transactions',['id'=>2,'handling_fee'=>30]);
    }
    public function test_paid_receipt_uses_saved_amounts_and_expires_when_confirmation_is_corrected()
    {
        DB::table('currencies')->updateOrInsert(['code' => 'ZMW'], ['name' => 'Zambian Kwacha', 'status' => 1]);
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates' => json_encode(['ZMW' => '25'])]);
        $id = $this->createRecord(['route' => 'Dubai', 'currency' => 'ZMW', 'expected_rate' => '0.04', 'amount' => '2500', 'invoice_reference' => 'INV-702']);
        $path = "/fcp/$id/receipt/2";
        $pendingImage = "/fcp/$id/receipt/1/image";
        $pendingPdf = "/fcp/$id/receipt/1?download=1";
        $paidImage = "$path/image";
        $this->get($path)->assertNotFound();
        $this->get("/fcp/$id")->assertOk()->assertDontSee('View receipt')->assertSee('Download summary')->assertSee('Image (PNG)');
        $png = $this->get($pendingImage)->assertOk()->assertHeader('Content-Type', 'image/png')->assertDownload("LUN5578-R1-summary.png");
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($png->getContent())[2]);
        $summary = $this->get($pendingPdf)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload("LUN5578-R1-summary.pdf");
        $this->assertStringStartsWith('%PDF-', $summary->getContent());
        $this->get("/fcp/$id/receipt/1")->assertNotFound();

        $confirmation = ['version' => 1, 'confirmed' => 1, 'received_at' => now()->format('Y-m-d\TH:i'), 'payment_reference' => 'BANK-100'];
        $this->post("/fcp/$id/paid", $confirmation)->assertRedirect("/fcp/$id");
        $this->get($pendingImage)->assertNotFound();
        $this->get($pendingPdf)->assertNotFound();
        $image = $this->get($paidImage)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertDownload("LUN5578-R2-receipt.png");
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($image->getContent())[2]);
        $this->assertNotSame($png->getContent(), $image->getContent());
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates' => json_encode(['ZMW' => '20'])]);

        $this->get("/fcp/$id")->assertOk()->assertSee($path);
        $this->get('/fcp')->assertOk()->assertSee($path);
        $this->get($path)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee("LUN5578-R2")->assertSee('BANK-100')->assertSee('INV-702')
            ->assertSee('cargo-logo-email.png')
            ->assertSee('USD 100.00')->assertSee('USD 2.00')->assertSee('USD 102.00')
            ->assertDontSee('ZMW 2,500.00');
        $pdf = $this->get("$path?download=1")->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload("LUN5578-R2.pdf");
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $staff = User::create(['name' => 'Other branch reviewer', 'email' => 'fcp-receipt-staff@test.example', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        $this->actingAs($staff)->get($path)->assertForbidden();
        $this->get($paidImage)->assertForbidden();
        $staff->givePermissionTo('view-fcp');
        $this->get($path)->assertNotFound();
        $this->get($paidImage)->assertNotFound();
        $this->get("$path?download=1")->assertNotFound();

        $this->actingAs($this->actor)->post("/fcp/$id/reopen", ['version' => 2, 'reason' => 'Correcting the reference'])->assertSessionHasNoErrors();
        $this->get($path)->assertNotFound();
        $this->get($paidImage)->assertNotFound();
        $this->get("$path?download=1")->assertNotFound();
        $this->post("/fcp/$id/paid", array_merge($confirmation, ['version' => 3, 'payment_reference' => 'BANK-101']))->assertRedirect();
        $this->get($path)->assertNotFound();
        $this->get("/fcp/$id/receipt/4")->assertOk()->assertSee('BANK-101')->assertDontSee('BANK-100');
    }
    public function test_permissions_and_cross_branch_access()
    {
        $id=$this->createRecord();
        $staff=User::create(['name'=>'Staff','email'=>'fcp-staff@test.example','password'=>bcrypt('test'),'role'=>User::STAFF]);
        $this->actingAs($staff); $this->get('/fcp')->assertForbidden();
        $staff->givePermissionTo('view-fcp','create-fcp');
        $this->get('/fcp')->assertOk()->assertDontSee('Example client');
        $this->get("/fcp/$id")->assertNotFound();
        $this->get("/fcp/$id/edit")->assertNotFound();
        $this->patchJson("/fcp/$id", ['version'=>1,'reason'=>'Attempt update'])->assertNotFound();
        $this->deleteJson("/fcp/$id", ['version'=>1,'reason'=>'Attempt removal'])->assertNotFound();
        $this->postJson('/fcp',$this->data())->assertUnprocessable();
        $this->postJson("/fcp/$id/paid",[])->assertForbidden();
        $this->postJson('/fcp/settings',[])->assertForbidden();
        $this->get('/fcp/export')->assertForbidden();
    }
    public function test_routes_invalid_amounts_and_currency_are_rejected()
    {
        foreach(['0','-1','1e4','NaN','0.001','10000000000'] as $amount) $this->postJson('/fcp',$this->data(['amount'=>$amount]))->assertUnprocessable();
        $this->postJson('/fcp',$this->data(['route'=>'London']))->assertUnprocessable();
        $this->postJson('/fcp',$this->data(['currency'=>'XXX']))->assertUnprocessable();
        $this->assertDatabaseCount('fcp_transactions',0);
    }
    public function test_excel_is_filtered_and_user_strings_cannot_be_formulas()
    {
        $this->createRecord(['client_name'=>'=1+1']); $this->createRecord(['route'=>'Dubai']);
        $response=$this->get('/fcp/export?route=China')->assertOk();
        $file=tempnam(sys_get_temp_dir(),'fcp-xlsx-'); file_put_contents($file,$response->streamedContent());
        try {
            $sheet=\PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getActiveSheet();
            $this->assertSame(2,$sheet->getHighestRow()); $this->assertSame('=1+1',$sheet->getCell('D2')->getValue());
            $this->assertSame('s',$sheet->getCell('D2')->getDataType()); $this->assertEquals(1020,$sheet->getCell('K2')->getValue());
        } finally { unlink($file); }
    }
    public function test_foreign_currency_conversion_snapshot_and_missing_rates()
    {
        DB::table('currencies')->updateOrInsert(['code'=>'ZMW'],['name'=>'Zambian Kwacha','status'=>1]);
        DB::table('currency_exchange_rates')->updateOrInsert(['from_currency' => 'USD', 'to_currency' => 'ZMW'], ['exchange_rate' => '20.92']);
        $this->postJson('/fcp',$this->data(['currency'=>'ZMW']))->assertUnprocessable();
        DB::table('currencies')->updateOrInsert(['code' => 'CNY'], ['name' => 'Chinese yuan', 'status' => 1]);
        DB::table('currencies')->updateOrInsert(['code' => 'AED'], ['name' => 'UAE dirham', 'status' => 1]);
        $this->get('/fcp')->assertOk()->assertSee('FCP exchange rates')->assertSee('3.665');
        $url = '/fcp/settings/exchange-rates';
        $rates = ['fx_version' => 1, 'fx_rates' => ['AED' => '3.665', 'ZMW' => '25', 'CNY' => '7.2']];
        $clerk = User::create(['name' => 'FCP rates clerk', 'email' => 'fcp-rates@test.example', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        $clerk->givePermissionTo('view-fcp', 'create-fcp');
        $this->actingAs($clerk)->postJson($url, $rates)->assertForbidden();
        $this->actingAs($this->actor)->postJson($url, ['fx_version' => 1, 'fx_rates' => ['ZMW' => '0']])
            ->assertUnprocessable()->assertJsonValidationErrors('fx_rates.ZMW');
        $this->post($url, $rates)->assertSessionHasNoErrors()->assertRedirect('/fcp#fcp-exchange-rates');
        $this->postJson($url, $rates)->assertUnprocessable()->assertJsonValidationErrors('fx_version');
        $this->assertDatabaseHas('fcp_events', ['actor_id' => $this->actor->id, 'event' => 'exchange_rates_changed']);
        $this->assertEqualsWithDelta(20.92, (float) DB::table('currency_exchange_rates')->where('from_currency', 'USD')->where('to_currency', 'ZMW')->value('exchange_rate'), 0.000001);

        $public = $this->getJson('/api/fcp/rate')->assertOk()->assertJsonPath('rates.USD.ZMW', '25.000000000000')
            ->assertJsonPath('rates.ZMW.CNY', '0.288000000000')->json('rates');
        $ledger = app(FcpLedger::class);
        $this->assertSame('2500.00', $ledger->convert('366.50', $public['AED']['ZMW']));
        $this->assertSame('2500.00', $ledger->convert('720', $public['CNY']['ZMW']));
        $id=$this->createRecord(['currency'=>'ZMW','supplier_currency'=>'USD','expected_rate'=>'0.04','amount'=>'2500','settings_version'=>2]);
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'supplier_amount'=>100,'total_funds'=>2550]);
        $clerk->givePermissionTo('edit-exchange-rates-fcp');
        $this->actingAs($clerk)->get('/fcp')->assertOk()->assertSee('Save FCP rates')->assertDontSee('Update default fee');
        $this->postJson('/fcp/settings', ['version'=>2, 'fee_percent'=>3, 'reason'=>'Attempt fee change'])->assertForbidden();
        $this->post($url, ['fx_version' => 2, 'fx_rates' => ['ZMW' => '30']])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('fcp_events', ['actor_id'=>$clerk->id, 'event'=>'exchange_rates_changed']);
        $this->actingAs($this->actor);
        $this->postJson('/fcp',$this->data(['currency'=>'ZMW','expected_rate'=>'0.04','settings_version'=>3]))->assertUnprocessable();
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'supplier_amount'=>100,'exchange_rate'=>'0.04']);
        $this->get('/fcp/'.$id)->assertOk()->assertSee('USD 100.00');
    }
    public function test_public_rate_only_exposes_configuration()
    {
        $this->getJson('/api/fcp/rate',['Origin'=>'https://www.newworldcargo.com'])->assertOk()->assertJson(['fee_bps'=>200,'routes'=>['Dubai','China']])->assertHeader('Access-Control-Allow-Origin','https://www.newworldcargo.com');
    }

    /** @dataProvider chinaReceiptCurrencies */
    public function test_china_receipts_use_the_original_today_cargo_logo(string $supplierCurrency, string $rate)
    {
        DB::table('currencies')->updateOrInsert(['code' => 'CNY'], ['name' => 'Chinese yuan', 'status' => 1]);
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates' => json_encode(['CNY' => '6.55'])]);
        $id = $this->createRecord(['route' => 'China', 'supplier_currency' => $supplierCurrency, 'expected_rate' => $rate]);
        $summary = $this->get("/fcp/$id/receipt/1/image")->assertOk()->getContent();
        $image = imagecreatefromstring($summary);
        $template = imagecreatefrompng(base_path('Modules/Fcp/Resources/images/payment-summary-template.png'));
        $this->assertSame(imagecolorat($template, 150, 50), imagecolorat($image, 150, 50));
        $this->post("/fcp/$id/paid", ['version' => 1, 'confirmed' => 1,
            'received_at' => now()->format('Y-m-d\TH:i'), 'payment_reference' => 'TEST-CNY'])->assertRedirect("/fcp/$id");
        $this->get("/fcp/$id/receipt/2")->assertOk()->assertSee('today-cargo-fcp-logo.png')->assertSee('alt="Today Cargo"', false);
        $this->get("/fcp/$id/receipt/2?download=1")->assertOk()->assertDownload("LUN5578-R2.pdf");
    }

    public static function chinaReceiptCurrencies(): array
    {
        return ['yuan payout' => ['CNY', '6.55'], 'dollar payout' => ['USD', '1']];
    }

    public function test_usd_receipts_follow_the_saved_pricing_method_and_balance_the_breakdown()
    {
        $ledger = app(FcpLedger::class);
        $fx = $ledger->exchange('EUR', 'AED', ['EUR' => '0.1', 'AED' => '3.665']);
        $snapshot = json_decode($fx['fx_snapshot'], true, 512, JSON_THROW_ON_ERROR) + ['rounding' => 'usd_first'];
        $bill = $ledger->calculatePayoutBill('300', '0.1', '3.665', 200);
        $record = (object) ($bill + ['currency' => 'EUR', 'supplier_currency' => 'AED', 'supplier_amount' => '300',
            'fx_snapshot' => json_encode($snapshot)]);
        $this->assertSame(['amount' => '81.86', 'handling_fee' => '1.64', 'total_funds' => '83.50',
            'supplier_amount' => '81.86'], $ledger->receiptAmountsInUsd($record));

        $fx = $ledger->exchange('ZMW', 'ZMW', ['ZMW' => '21.15']);
        $sameCurrency = (object) ($ledger->calculate('10', 200) + ['currency' => 'ZMW', 'supplier_currency' => 'ZMW', 'supplier_amount' => '10'] + $fx);
        $amounts = $ledger->receiptAmountsInUsd($sameCurrency);
        $this->assertSame('0.48', $amounts['total_funds']);
        $this->assertSame($amounts['total_funds'], bcadd($amounts['amount'], $amounts['handling_fee'], 2));
    }

    public function test_fixed_supplier_payout_calculates_the_customer_bill_and_preserves_the_requested_payout()
    {
        DB::table('currencies')->updateOrInsert(['code' => 'ZMW'], ['name' => 'Zambian kwacha', 'status' => 1]);
        DB::table('currencies')->updateOrInsert(['code' => 'CNY'], ['name' => 'Chinese yuan', 'status' => 1]);
        DB::table('fcp_settings')->where('id', 1)->update(['fx_rates' => json_encode(['ZMW' => '21.02', 'CNY' => '6.55'])]);
        $rate = app(FcpLedger::class)->exchange('ZMW', 'CNY')['exchange_rate'];
        $data = $this->data([
            'amount_basis' => 'receive', 'receiving_amount' => '150.00', 'amount' => '1.00',
            'currency' => 'ZMW', 'supplier_currency' => 'CNY', 'expected_rate' => $rate,
        ]);

        $this->postJson('/fcp', array_replace($data, ['receiving_amount' => '0']))->assertUnprocessable()
            ->assertJsonValidationErrors('receiving_amount');
        $this->postJson('/fcp', array_replace($data, ['expected_rate' => '0.3']))->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_currency');
        $this->post('/fcp', $data)->assertSessionHasNoErrors()->assertRedirect('/fcp/1');
        $this->post('/fcp', $data)->assertSessionHasNoErrors()->assertRedirect('/fcp/1');
        $this->postJson('/fcp', array_replace($data, ['receiving_amount' => '151.00']))->assertUnprocessable()
            ->assertJsonValidationErrors('receiving_amount');
        $this->postJson('/fcp', array_replace($data, ['amount_basis' => 'send', 'amount' => '481.37']))->assertUnprocessable();
        $this->assertDatabaseCount('fcp_transactions', 1);
        $this->assertDatabaseHas('fcp_transactions', [
            'id' => 1, 'amount' => 481.36, 'handling_fee' => 9.67, 'total_funds' => 491.03, 'supplier_amount' => 150,
        ]);
        $snapshot = DB::table('fcp_transactions')->where('id', 1)->value('fx_snapshot');
        $this->assertSame('receive', json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR)['amount_basis']);
        $this->assertSame([
            'amount' => '1731.34', 'handling_fee' => '34.69', 'total_funds' => '1766.03', 'fee_bps' => 200,
        ], app(FcpLedger::class)->calculatePayoutBill('300', '21.15', '3.665', 200));
        $this->post('/fcp/1/fee', ['version' => 1, 'fee_percent' => '0', 'reason' => 'Test fee change'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseHas('fcp_transactions', ['id' => 1, 'handling_fee' => 0, 'total_funds' => 481.36, 'supplier_amount' => 150]);

    }

    public function test_top_bar_exchange_rate_forms_keep_parcel_and_fcp_settings_separate()
    {
        $pair = ['from_currency' => 'USD', 'to_currency' => 'ZMW'];
        $otherPair = ['from_currency' => 'USD', 'to_currency' => 'AED'];
        DB::table('currency_exchange_rates')->updateOrInsert($pair, ['exchange_rate' => '20.92']);
        DB::table('currency_exchange_rates')->updateOrInsert($otherPair, ['exchange_rate' => '3.67']);
        DB::table('currencies')->updateOrInsert(['code' => 'ZMW'], ['name' => 'Zambian kwacha', 'status' => 1]);
        $this->get('/fcp/create')->assertOk()->assertSee('System &amp; Parcels', false)->assertSee('FCP Transfers')
            ->assertSee('Saved parcel rate')->assertSee('dialog-fcp-rate-AED');

        $staff = User::create(['name' => 'Parcel cashier', 'email' => 'parcel-cashier@test.example', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        $this->actingAs($staff)->postJson('/currency/update-rates', ['exchange_rate' => '21.15'])->assertForbidden();
        $this->postJson('/currency/delete')->assertForbidden();
        foreach (['edit-exchange-rates', 'reset-exchange-rates'] as $permission) {
            \Spatie\Permission\Models\Permission::firstOrCreate(
                ['name' => $permission, 'guard_name' => 'web'],
                ['permission_group_id' => DB::table('permission_groups')->value('id')]
            );
        }
        $this->actor->givePermissionTo('edit-exchange-rates', 'reset-exchange-rates');
        $this->actingAs($this->actor)->from('/fcp/create')->post('/currency/update-rates', ['exchange_rate' => '21.15'])
            ->assertSessionHasNoErrors()->assertRedirect('/fcp/create');
        $this->assertDatabaseHas('currency_exchange_rates', $pair + ['exchange_rate' => 21.15]);
        $this->assertDatabaseHas('currency_exchange_rates', $otherPair + ['exchange_rate' => 3.67]);
        $this->getJson('/api/fcp/rate')->assertOk()->assertJsonPath('rates.USD.AED', '3.665000000000')
            ->assertJsonPath('rates.USD.ZMW', null);

        $this->from('/fcp/create')->post('/fcp/settings/exchange-rates', [
            'fx_version' => 1, 'fx_rates' => ['ZMW' => '25'], 'from_exchange_dialog' => '1',
        ])->assertSessionHasNoErrors()->assertSessionHas('show_fcp_exchange_rates', true)->assertRedirect('/fcp/create');
        $this->getJson('/api/fcp/rate')->assertOk()->assertJsonPath('rates.USD.ZMW', '25.000000000000');
        $this->assertDatabaseHas('currency_exchange_rates', $pair + ['exchange_rate' => 21.15]);
        $this->postJson('/currency/delete')->assertOk();
        $this->assertDatabaseMissing('currency_exchange_rates', $pair);
        $this->assertDatabaseHas('currency_exchange_rates', $otherPair + ['exchange_rate' => 3.67]);
        $this->getJson('/api/fcp/rate')->assertOk()->assertJsonPath('rates.USD.ZMW', '25.000000000000');
    }

    public function test_currencies_page_can_manage_only_fcp_rates_with_supervisor_permission()
    {
        $path = route('currencies.index', [], false);
        $save = '/fcp/settings/exchange-rates';
        $global = ['from_currency' => 'USD', 'to_currency' => 'ZMW'];
        DB::table('currency_exchange_rates')->updateOrInsert($global, ['exchange_rate' => '20.92']);
        DB::table('currencies')->updateOrInsert(['code' => 'CNY'], ['name' => 'Chinese yuan', 'status' => 1]);
        \Spatie\Permission\Models\Permission::firstOrCreate(
            ['name' => 'view-currencies', 'guard_name' => 'web'],
            ['permission_group_id' => DB::table('permission_groups')->value('id')]
        );
        $this->actor->givePermissionTo('view-currencies');
        $clerk = User::create(['name' => 'FCP currencies clerk', 'email' => 'currency-clerk@test.example', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        $clerk->givePermissionTo('view-currencies', 'view-fcp');
        $this->actingAs($clerk)->get($path)->assertOk()->assertSee('currency-fcp-rate-CNY')->assertDontSee('Save FCP rates');
        $this->postJson($save, ['fx_version' => 1, 'fx_rates' => ['CNY' => '7.2']])->assertForbidden();

        $this->actingAs($this->actor)->get($path)->assertOk()->assertSee('currency-fcp-rate-CNY')->assertSee('Save FCP rates');
        foreach (['7.2', '7.35', null] as $index => $rate) {
            $this->from($path)->post($save, ['fx_version' => $index + 1, 'fx_rates' => ['CNY' => $rate], 'from_currencies_page' => '1'])
                ->assertSessionHasNoErrors()->assertRedirect($path);
            $stored = app(FcpLedger::class)->baseRates(DB::table('fcp_settings')->find(1));
            $this->assertSame($rate, $stored['CNY'] ?? null);
            $this->assertSame('3.665', $stored['AED']);
            $this->assertDatabaseHas('currency_exchange_rates', $global + ['exchange_rate' => 20.92]);
        }
    }

    public function test_suppliers_are_shared_while_customers_and_transactions_stay_branch_scoped()
    {
        $this->get('/fcp/create')->assertOk()->assertSee('Add client')->assertSee('Add supplier');
        $otherBranch = Branch::create(['name' => 'Other branch', 'code' => 2, 'email' => 'fcp-other-branch@test.example', 'user_id' => $this->actor->id, 'is_archived' => 0]);
        $customer = ['branch_id' => $this->branch->id, 'first_name' => 'Example', 'last_name' => 'Ngoma', 'email' => 'example.ngoma@test.example', 'phone' => '+260975010802'];
        $url = '/fcp/contacts/customers';
        $id = $this->postJson($url, $customer)->assertCreated()->assertJsonPath('name', 'Example Ngoma')->json('id');
        $this->postJson($url, $customer)->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertDatabaseHas('audit_logs', ['event' => 'fcp_customer_created', 'auditable_id' => $id]);

        $contacts = '/fcp/contacts?branch_id=';
        $this->getJson($contacts.$this->branch->id.'&type=client&q=ngoma+example')->assertOk()->assertJsonPath('0.id', $id);
        $this->getJson($contacts.$this->branch->id.'&type=client&q=0975010802')->assertOk()->assertJsonPath('0.id', $id);
        $this->getJson($contacts.$otherBranch->id.'&type=client&q=example')->assertOk()->assertExactJson([]);
        $data = $this->data(['client_id' => $id, 'client_name' => 'Example Ngoma', 'supplier_name' => 'New Factory', 'supplier_phone' => '+86 138 0013 8000', 'supplier_email' => 'orders@factory.test']);
        $this->postJson('/fcp', array_replace($data, ['branch_id' => $otherBranch->id]))->assertUnprocessable()->assertJsonValidationErrors('client_name');
        $this->postJson('/fcp', array_replace($data, ['client_name' => 'Another person']))->assertUnprocessable()->assertJsonValidationErrors('client_name');
        $this->postJson('/fcp', array_replace($data, ['supplier_phone' => '13800138000']))->assertUnprocessable()->assertJsonValidationErrors('supplier_phone');
        $this->post('/fcp', $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson('/fcp', array_replace($data, ['supplier_email' => 'different@factory.test']))->assertUnprocessable()->assertJsonValidationErrors('request_key');
        $this->post('/fcp', $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertDatabaseCount('fcp_transactions', 1);
        $this->assertDatabaseHas('fcp_transactions', ['client_id' => $id, 'client_name' => 'Example Ngoma', 'supplier_name' => 'New Factory', 'supplier_phone' => '+8613800138000', 'supplier_email' => 'orders@factory.test']);
        $supplier = [['name' => 'New Factory', 'phone' => '+8613800138000', 'email' => 'orders@factory.test']];
        $this->getJson($contacts.$this->branch->id.'&type=supplier&q=factory')->assertOk()->assertExactJson($supplier);
        $this->getJson($contacts.$otherBranch->id.'&type=supplier&q=factory')->assertOk()->assertExactJson($supplier);

        $staff = User::create(['name' => 'FCP clerk', 'email' => 'fcp-contact-clerk@test.example', 'password' => bcrypt('test'), 'role' => User::STAFF]);
        $otherBranch->update(['user_id' => $staff->id]);
        $this->actingAs($staff)->getJson($contacts.$otherBranch->id.'&type=supplier&q=factory')->assertForbidden();
        $staff->givePermissionTo('view-fcp', 'create-fcp');
        $this->getJson($contacts.$this->branch->id.'&type=client&q=example')->assertForbidden();
        $this->getJson($contacts.$otherBranch->id.'&type=client&q=example')->assertOk()->assertExactJson([]);
        $this->getJson($contacts.$otherBranch->id.'&type=supplier&q=factory')->assertOk()->assertExactJson($supplier);
        $this->get('/fcp/1')->assertNotFound();
        $this->get('/fcp/create')->assertOk()->assertDontSee('Add client')->assertSee('Add supplier');
        $this->postJson($url, array_replace($customer, ['branch_id' => $otherBranch->id]))->assertForbidden();
    }
}
