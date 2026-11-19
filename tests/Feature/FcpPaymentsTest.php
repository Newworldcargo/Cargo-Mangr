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
        $this->actingAs($this->actor);
        $this->branch=Branch::create(['name'=>'FCP Lusaka','code'=>1,'email'=>'fcp-branch@test.example','user_id'=>$this->actor->id,'is_archived'=>0]);
        DB::table('currencies')->where('code','USD')->update(['status'=>1,'default'=>1]);
    }
    private function data(array $extra=[]): array { return array_merge(['request_key'=>(string)Str::uuid(),'branch_id'=>$this->branch->id,'client_name'=>'Example client','supplier_name'=>'Example supplier','route'=>'China','currency'=>'USD','supplier_currency'=>'USD','expected_rate'=>'1','amount'=>'1000.00','settings_version'=>1],$extra); }
    private function createRecord(array $extra=[]): int { $this->post('/fcp',$this->data($extra))->assertSessionHasNoErrors()->assertRedirect(); return DB::table('fcp_transactions')->max('id'); }
    public function test_exact_fee_rounding_and_limits()
    {
        $ledger=app(FcpLedger::class);
        $this->assertSame('1020.00',$ledger->calculate('1000',200)['total_funds']);
        $this->assertSame('0.01',$ledger->calculate('0.25',200)['handling_fee']);
        $this->assertSame('0.00',$ledger->calculate('0.01',200)['handling_fee']);
        $this->assertSame('19999999999.98',$ledger->calculate('9999999999.99',10000)['total_funds']);
    }
    public function test_pages_idempotency_and_server_owned_totals()
    {
        $data=$this->data(['handling_fee'=>'0','total_funds'=>'1']);
        $this->post('/fcp',$data)->assertSessionHasNoErrors(); $this->post('/fcp',$data)->assertSessionHasNoErrors();
        $this->postJson('/fcp',array_merge($data,['amount'=>'2000']))->assertUnprocessable();
        $this->assertDatabaseCount('fcp_transactions',1); $this->assertDatabaseHas('fcp_transactions',['amount'=>'1000','handling_fee'=>'20','total_funds'=>'1020']);
        $this->get('/fcp')->assertOk()->assertSee('Example client'); $this->get('/fcp/create')->assertOk()->assertSee('Total funds'); $this->get('/fcp/1')->assertOk()->assertSee('Confirm supplier receipt');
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
    public function test_permissions_and_cross_branch_access()
    {
        $id=$this->createRecord();
        $staff=User::create(['name'=>'Staff','email'=>'fcp-staff@test.example','password'=>bcrypt('test'),'role'=>User::STAFF]);
        $this->actingAs($staff); $this->get('/fcp')->assertForbidden();
        $staff->givePermissionTo('view-fcp','create-fcp');
        $this->get('/fcp')->assertOk()->assertDontSee('Example client');
        $this->get("/fcp/$id")->assertNotFound();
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
        DB::table('currency_exchange_rates')->where('from_currency','USD')->where('to_currency','ZMW')->delete();
        DB::table('currency_exchange_rates')->where('from_currency','ZMW')->where('to_currency','USD')->delete();
        $this->postJson('/fcp',$this->data(['currency'=>'ZMW']))->assertUnprocessable();
        DB::table('currency_exchange_rates')->insert(['from_currency'=>'USD','to_currency'=>'ZMW','exchange_rate'=>25,'created_at'=>now(),'updated_at'=>now()]);
        $id=$this->createRecord(['currency'=>'ZMW','supplier_currency'=>'USD','expected_rate'=>'0.04','amount'=>'2500']);
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'supplier_amount'=>100,'total_funds'=>2550]);
        DB::table('currency_exchange_rates')->where('from_currency','USD')->where('to_currency','ZMW')->update(['exchange_rate'=>30]);
        $this->postJson('/fcp',$this->data(['currency'=>'ZMW','expected_rate'=>'0.04']))->assertUnprocessable();
        $this->assertDatabaseHas('fcp_transactions',['id'=>$id,'supplier_amount'=>100,'exchange_rate'=>'0.04']);
        $this->get('/fcp/'.$id)->assertOk()->assertSee('USD 100.00');
    }
    public function test_public_rate_only_exposes_configuration()
    {
        $this->getJson('/api/fcp/rate',['Origin'=>'https://www.newworldcargo.com'])->assertOk()->assertJson(['fee_bps'=>200,'routes'=>['Dubai','China']])->assertHeader('Access-Control-Allow-Origin','https://www.newworldcargo.com');
    }
}
