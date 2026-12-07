<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Entities\{Branch, Client};
use Modules\Reports\Services\OperationalReports;
use Tests\TestCase;

class OperationalReportsTest extends TestCase
{
    use RefreshDatabase;
    private User $actor;
    private Branch $branch;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actor = User::create(['name'=>'Reports Admin','email'=>'sales@test.example','password'=>bcrypt('test'),'role'=>User::ADMIN]);
        $this->actingAs($this->actor);
        $this->branch = Branch::create(['name'=>'Test Lusaka','code'=>1,'email'=>'branch@test.example','user_id'=>$this->actor->id,'is_archived'=>0]);
        $this->client = Client::create(['name'=>'Test Customer','code'=>1,'email'=>'customer@test.example','user_id'=>$this->actor->id,'branch_id'=>$this->branch->id,'is_archived'=>0,'responsible_mobile'=>'260970000001']);
        DB::table('currencies')->where('code','USD')->update(['default'=>1, 'status'=>1]);
        DB::table('currencies')->where('code','ZMW')->update(['status'=>1]);
    }

    private function insert(string $kind, array $data = []): int
    {
        return DB::table('operational_report_entries')->insertGetId(array_merge(['branch_id'=>$this->branch->id,'kind'=>$kind,'reference'=>uniqid('test-'),'event_date'=>'2026-10-10','client_id'=>$this->client->id,'officer_id'=>$this->actor->id,'cargo_mode'=>'Air','market'=>'Zambia','details'=>'{}','created_by'=>$this->actor->id,'updated_by'=>$this->actor->id,'created_at'=>now(),'updated_at'=>now()],$data));
    }

    private function summary(string $report, string $currency = 'USD'): array
    {
        return app(OperationalReports::class)->summary($this->actor, $report, '2026-10', null, $currency);
    }

    public function test_module_pages_and_all_register_forms_render(): void
    {
        $this->get('/reports')->assertOk()->assertSee('Customer Care')->assertSee('Dispatch')->assertSee('Monthly Storage Fees');
        foreach (\Modules\Reports\Services\ReportCatalogue::all() as $report=>$definition) {
            $this->get('/reports/'.$report)->assertOk()->assertSee($definition['title']);
            foreach ($definition['kinds'] as $kind) $this->get('/reports/'.$report.'/register/'.$kind.'/create')->assertOk()->assertSee('Save entry')->assertSee('Test Lusaka');
        }
    }

    public function test_clients_are_deduplicated_and_case_balances_include_prior_months(): void
    {
        $this->insert('contact',['entry_type'=>'Contact']);
        $this->insert('contact',['entry_type'=>'Reminder','cargo_mode'=>'Sea']);
        $this->insert('case',['event_date'=>'2026-09-12','entry_type'=>'Complaint','resolved_date'=>'2026-10-15']);
        $this->insert('case',['event_date'=>'2026-10-12','entry_type'=>'Complaint']);
        $this->insert('case',['event_date'=>'2026-09-12','entry_type'=>'Service case']);
        $sections=$this->summary('customer-care');
        $this->assertEquals(['Unique clients engaged',1,1,1],$sections[0]['rows'][0]);
        $this->assertEquals(['All cases',2,1,1,2],$sections[2]['rows'][0]);
        $this->assertEquals(['Complaints',1,1,1,1],$sections[2]['rows'][1]);
    }

    public function test_storage_currencies_and_transaction_dates_are_separate(): void
    {
        $this->insert('storage',['destination'=>'Kitwe','entry_type'=>'Billed','currency'=>'USD','amount'=>'100.25']);
        $this->insert('storage',['destination'=>'Kitwe','entry_type'=>'Received','currency'=>'USD','amount'=>'30.10']);
        $this->insert('storage',['destination'=>'Kitwe','entry_type'=>'Waiver','currency'=>'USD','amount'=>'5.00']);
        $this->insert('storage',['destination'=>'Kitwe','entry_type'=>'Billed','currency'=>'ZMW','amount'=>'9000.00']);
        $this->insert('storage',['destination'=>'Kitwe','entry_type'=>'Billed','currency'=>'USD','amount'=>'999.00','event_date'=>'2026-11-01']);
        $this->assertEquals(['Kitwe','100.25','0.00','100.25','30.10','0.00','30.10','5.00','95.25'],$this->summary('storage-fees')[0]['rows'][0]);
    }

    public function test_contact_save_duplicate_protection_audit_and_optimistic_edit(): void
    {
        $data=['branch_id'=>$this->branch->id,'reference'=>'CONTACT-1','event_date'=>'2026-10-20','client_id'=>$this->client->id,'officer_id'=>$this->actor->id,'market'=>'Zambia','cargo_mode'=>'Air','entry_type'=>'Reminder','channel'=>'Phone'];
        $url='/reports/customer-care/register/contact';
        $this->post($url,$data)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson($url,$data)->assertUnprocessable()->assertJsonValidationErrors('reference');
        $entry=DB::table('operational_report_entries')->first();
        $this->assertDatabaseCount('operational_report_entries',1);
        $this->put($url.'/'.$entry->id,$data+['version'=>1,'notes'=>'Follow up'])->assertSessionHasNoErrors();
        $this->putJson($url.'/'.$entry->id,$data+['version'=>1])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertDatabaseHas('audit_logs',['event'=>'report_entry_created']);
        $this->assertDatabaseHas('audit_logs',['event'=>'report_entry_updated']);
        $this->get($url.'/'.$entry->id)->assertOk()->assertSee('Follow up')->assertSee('History')->assertSee('Reports Admin');
        $this->assertDatabaseCount('shipments',0);
    }

    public function test_delivery_requires_trip_and_proof_and_retry_does_not_duplicate(): void
    {
        $this->insert('trip',['reference'=>'TRIP-1']);
        $data=['branch_id'=>$this->branch->id,'reference'=>'DEL-1','event_date'=>'2026-10-20','client_id'=>$this->client->id,'destination'=>'Kitwe','cargo_mode'=>'Air','trip_ref'=>'TRIP-1','status'=>'Delivered'];
        $url='/reports/copperbelt-deliveries/register/delivery';
        $this->postJson($url,$data)->assertUnprocessable()->assertJsonValidationErrors('pod_ref');
        $data['status']='Failed';
        $this->post($url,$data)->assertSessionHasNoErrors();
        $id=DB::table('operational_report_entries')->where('kind','delivery')->value('id');
        $this->assertEmpty($this->summary('copperbelt-deliveries')[0]['rows']);
        $data['status']='Delivered';$data['pod_ref']='POD-1';$data['version']=1;
        $this->put($url.'/'.$id,$data)->assertSessionHasNoErrors();
        $this->assertEquals(['Kitwe',1,0,1],$this->summary('copperbelt-deliveries')[0]['rows'][0]);
        $this->assertEquals(1,DB::table('operational_report_entries')->where('kind','delivery')->count());
    }

    public function test_waiver_requires_approval_and_does_not_post_a_payment(): void
    {
        $data=['branch_id'=>$this->branch->id,'reference'=>'ST-1','event_date'=>'2026-10-20','client_id'=>$this->client->id,'officer_id'=>$this->actor->id,'destination'=>'Kitwe','cargo_mode'=>'Air','entry_type'=>'Waiver','currency'=>'USD','amount'=>'10.25','invoice_ref'=>'INV-1'];
        $this->postJson('/reports/storage-fees/register/storage',$data)->assertUnprocessable()->assertJsonValidationErrors('approval_ref');
        $this->post('/reports/storage-fees/register/storage',$data+['approval_ref'=>'APPROVAL-1'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('billing_payments',0);
    }

    public function test_branch_scopes_and_separate_write_export_permissions(): void
    {
        $other=Branch::create(['name'=>'Other branch','code'=>2,'email'=>'other@test.example','user_id'=>0,'is_archived'=>0]);
        $this->insert('contact',['branch_id'=>$other->id,'reference'=>'PRIVATE-ENTRY']);
        $staff=User::create(['name'=>'Branch Officer','email'=>'officer@test.example','password'=>bcrypt('test'),'role'=>User::STAFF]);
        DB::table('branches')->where('id',$this->branch->id)->update(['user_id'=>$staff->id]);
        $staff->givePermissionTo('view-customer-care-reports');
        $this->actingAs($staff);
        $this->get('/reports/customer-care')->assertOk()->assertDontSee('PRIVATE-ENTRY');
        $this->getJson('/reports/customer-care?branch_id='.$other->id)->assertUnprocessable();
        $this->get('/reports/customer-care/register/contact/create')->assertForbidden();
        $this->get('/reports/customer-care/export')->assertForbidden();
        $this->get('/reports/storage-fees')->assertForbidden();
    }

    public function test_csv_export_has_all_rows_not_only_page_and_neutralizes_formulas(): void
    {
        for($i=0;$i<35;$i++) $this->insert('storage',['reference'=>'ROW-'.$i,'destination'=>'=HYPERLINK("bad")','entry_type'=>'Received','currency'=>'USD','amount'=>'1.00']);
        $response=$this->get('/reports/storage-fees/export?month=2026-10&currency=USD')->assertOk();
        $csv=$response->streamedContent();
        $this->assertStringContainsString('ROW-34',$csv);
        $this->assertStringContainsString("'=HYPERLINK",$csv);
        $this->assertStringContainsString('35.00',$csv);
    }

    public function test_real_browser_report_workflows(): void
    {
        if (getenv('NWC_REPORTS_LIVE_UAT') !== '1') $this->markTestSkipped('Opt-in isolated browser test: NWC_REPORTS_LIVE_UAT=1.');
        DB::table('drivers')->insert(['code'=>1,'user_id'=>$this->actor->id,'name'=>'Test Driver','email'=>'driver@test.example','branch_id'=>$this->branch->id]);
        $directory='/tmp/nwc-sales-uat-'.bin2hex(random_bytes(8));
        mkdir($directory,0700);mkdir($directory.'/sessions',0700);
        $database=$directory.'/database.sqlite';
        $copy=new \PDO('sqlite:'.$database);
        foreach(DB::select("SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'") as $table){
            $copy->exec($table->sql);
            foreach(DB::table($table->name)->get() as $row){
                $values=(array)$row;
                $columns=implode(',',array_map(fn($column)=>'"'.str_replace('"','""',$column).'"',array_keys($values)));
                $statement=$copy->prepare('INSERT INTO "'.$table->name.'" ('.$columns.') VALUES ('.implode(',',array_fill(0,count($values),'?')).')');
                $statement->execute(array_values($values));
            }
        }
        foreach(DB::select("SELECT sql FROM sqlite_master WHERE type IN ('index','trigger') AND sql IS NOT NULL") as $object)$copy->exec($object->sql);
        $copy=null;
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
        $address=stream_socket_get_name($socket,false);fclose($socket);
        $server=new \Symfony\Component\Process\Process([PHP_BINARY,'-S',$address,'tests/Browser/sales-live-router.php'],base_path(),['APP_ENV'=>'testing','APP_CONFIG_CACHE'=>$directory.'/config.php','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>$database,'NWC_SALES_TEST_DB'=>$database,'SESSION_DRIVER'=>'array','CACHE_DRIVER'=>'array','MAIL_MAILER'=>'array','QUEUE_CONNECTION'=>'sync']);
        $server->disableOutput();
        $server->start();
        try {
            usleep(500000);
            $browser=new \Symfony\Component\Process\Process(['node','tests/Browser/reports-live-uat.cjs'],base_path(),['NWC_SALES_TEST_URL'=>'http://'.$address,'PLAYWRIGHT_MODULE'=>getenv('PLAYWRIGHT_MODULE') ?: '@playwright/test']);
            $browser->setTimeout(240);$browser->run();
            $this->assertTrue($browser->isSuccessful(),$browser->getOutput().$browser->getErrorOutput());
            fwrite(STDOUT,$browser->getOutput());
            $copy=new \PDO('sqlite:'.$database);
            $this->assertEquals(12,$copy->query('SELECT COUNT(*) FROM operational_report_entries')->fetchColumn());
        } finally {
            $server->stop();$copy=null;
            foreach(glob($directory.'/sessions/*') as $file)unlink($file);
            rmdir($directory.'/sessions');foreach(glob($directory.'/*') as $file)unlink($file);rmdir($directory);
        }
    }
}
