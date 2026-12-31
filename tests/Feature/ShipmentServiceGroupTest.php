<?php

namespace Tests\Feature;

use App\Models\Transxn;
use App\Models\User;
use App\Services\ShipmentServiceGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Modules\Reports\Services\FinancialOverview;
use Modules\Reports\Services\NwcReportService;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class ShipmentServiceGroupTest extends TestCase
{
    use RefreshDatabase;

    private function payment(string $code, ?string $service = null, ?string $cargo = null, int $owner = 1): int
    {
        if ($cargo && !Schema::hasColumn('shipments', 'consignment_id')) {
            Schema::table('shipments', fn ($table) => $table->unsignedBigInteger('consignment_id')->nullable());
        }
        $freight = $cargo ? DB::table('consignments')->insertGetId([
            'name' => $code, 'consignment_code' => $code, 'cargo_type' => $cargo,
        ]) : null;
        $id = DB::table('shipments')->insertGetId([
            'code' => $code, 'status_id' => 1, 'type' => 1, 'shipping_date' => now(),
            'client_id' => 1, 'paid' => 1, 'from_country_id' => 1, 'to_country_id' => 1,
            'booking_source' => $service ? 'online_booking' : null,
        ] + ($freight ? ['consignment_id' => $freight] : []));
        if ($service) {
            DB::table('online_booking_requests')->insert([
                'shipment_id' => $id, 'reference' => $code, 'client_id' => $owner, 'branch_id' => 1,
                'status' => 'accepted', 'service' => $service, 'pickup_address' => 'Depot',
                'destination_address' => 'Station', 'recipient_name' => 'Test', 'recipient_phone' => '000', 'payload' => '{}',
            ]);
        }
        Transxn::create(['shipment_id' => $id, 'receipt_number' => $code, 'total' => 100,
            'currency' => 'ZMW', 'status' => 'completed']);

        return $id;
    }

    public function test_financial_overview_uses_posting_dates_native_currency_and_one_refund_source(): void
    {
        $local = $this->payment('LOCAL', 'local');
        $air = $this->payment('AIR', null, 'air');
        $old = $this->payment('OLD', null, 'sea');
        $day = now()->startOfDay();
        $post = function ($id, $amount, $currency, $date, $status = 'active', $refunded = false) {
            DB::table('shipment_payment_receipts')->insert(['shipment_id'=>$id,'method_of_payment'=>'mtn',
                'currency'=>$currency,'amount'=>$amount,'status'=>$status,'created_at'=>$date,'refunded'=>$refunded]);
        };
        $post($local, 60.05, 'ZMW', $day);
        $post($local, 39.95, 'ZMW', $day->copy()->endOfDay());
        $post($local, 500, 'ZMW', $day, 'voided_duplicate');
        $post($local, 500, 'ZMW', $day->copy()->addDay());
        $post($air, 32.25, 'USD', $day);
        $post($old, 100, null, $day->copy()->subDay(), 'active', true);
        $invoice = Transxn::where('shipment_id',$local)->firstOrFail();
        $invoice->update(['status'=>'partially_refunded','refunded_at'=>$day,'refunded_amount'=>25]);
        $user = User::create(['name'=>'Finance','email'=>'finance@example.test','password'=>bcrypt('test'),'role'=>User::ADMIN]);
        foreach ([['approved', 15, $day], ['pending', 75, $day], ['approved', 10, $day->copy()->subDay()]] as [$status,$amount,$date]) {
            DB::table('refund_requests')->insert(['shipment_id'=>$local,'transxn_id'=>$invoice->id,'requested_by'=>$user->id,
                'status'=>$status,'refund_type'=>'partial','amount'=>$amount,'refunded_at'=>$date]);
        }
        Transxn::where('shipment_id',$old)->update(['status'=>'refunded','refunded_at'=>$day,'currency'=>null]);
        foreach (['purchase'=>50000,'delivery'=>-200,'daily'=>-500,'fee_reversal'=>100,
            'commission_pending'=>350,'commission_reversal'=>-50] as $kind=>$amount) {
            DB::table('operator_entries')->insert(['kind'=>$kind,'amount_minor'=>$amount,'reference'=>$kind.':fixture',
                'user_id'=>$user->id,'terms_id'=>1,'role'=>$kind === 'daily' ? 'agent' : 'driver','created_at'=>$day]);
        }
        $report = app(FinancialOverview::class)->report($day, $day);
        $this->assertSame(0, $report['missingReceipts']);
        $this->assertSame(3225, $report['currencies']['USD']['services']['international']['net']);
        $this->assertSame(8500, $report['currencies']['ZMW']['services']['local']['net']);
        $this->assertSame(-10000, $report['currencies']['ZMW']['services']['international']['net']);
        $this->assertSame(1, $report['fallback']);
        $this->assertSame(1, $report['legacy']);
        $this->assertSame(600, $report['fees']);
        $this->assertSame(300, $report['commissions']);
        $this->assertSame(-1200, $report['contribution']);
        $this->assertSame(50000, $report['operators']['driver']['purchase']);
        $this->assertSame(500, $report['operators']['agent']['netFees']);
    }

    public function test_missing_receipts_are_visible_for_review_without_inflating_collections(): void
    {
        $id = $this->payment('MISSING-ONE', 'local');
        DB::table('shipment_payment_receipts')->insert(['shipment_id'=>$id,'method_of_payment'=>'cash_payment',
            'amount'=>100,'created_at'=>now(),'status'=>'voided_duplicate']);
        $this->actingAs(User::create(['name'=>'Finance Admin','email'=>'finance@example.test',
            'password'=>bcrypt('test'),'role'=>User::ADMIN,'verified'=>true]));
        DB::table('currencies')->where('code','USD')->update(['default'=>1]);
        $this->get(route('reports.nwc.financial'))->assertOk()->assertSee('Review all dates')
            ->assertViewHas('report', fn ($report) => $report['missingReceipts'] === 1 && $report['contribution'] === 0);
        $this->get(route('transxn.index', ['reconciliation'=>'missing_receipt']))->assertOk()->assertSee('MISSING-ONE');
    }

    public function test_financial_overview_includes_receipts_beyond_the_transaction_display_limit(): void
    {
        $id = $this->payment('CITY', 'intercity');
        $row = ['shipment_id'=>$id,'method_of_payment'=>'cash_payment','amount'=>0.01,'created_at'=>now()];
        foreach (array_chunk(array_fill(0, 501, $row), 100) as $chunk) {
            DB::table('shipment_payment_receipts')->insert($chunk);
        }
        $report = app(FinancialOverview::class)->report(now(), now());
        $this->assertSame(501, $report['contribution']);
        $this->assertSame(501, $report['legacy']);
    }

    public function test_new_installation_can_classify_bookings_without_the_legacy_link(): void
    {
        $this->payment('NEW', 'local');
        $this->payment('MANUAL');
        $groups = new ShipmentServiceGroup();
        $this->assertSame(['local', 'unclassified'], $groups->withGroup(Transxn::query())
            ->orderBy('id')->get()->pluck('shipment_service')->all());
    }

    public function test_booking_evidence_has_priority_and_unknown_records_remain_visible(): void
    {
        $this->payment('AIR', null, 'air');
        $this->payment('SEA', null, 'sea');
        $this->payment('IMPORT', 'import');
        $this->payment('CITY', 'intercity');
        $this->payment('HOME', 'local', 'air');
        $this->payment('CUSTOM', 'custom', 'sea');
        $this->payment('UNKNOWN');
        $this->payment('MISMATCH', 'local', 'sea', 2);
        $this->payment('PENDING', 'local');
        DB::table('online_booking_requests')->where('reference', 'PENDING')->update(['status' => 'pending']);
        $groups = new ShipmentServiceGroup();
        foreach (['local' => ['CITY','HOME'], 'international' => ['AIR','SEA','IMPORT'],
            'unclassified' => ['CUSTOM','UNKNOWN','MISMATCH','PENDING']] as $group => $expected) {
            $query = $groups->filter(Transxn::query(), $group);
            $this->assertEqualsCanonicalizing($expected, $query->pluck('receipt_number')->all());
        }
    }

    public function test_split_receipts_count_once_and_filter_survives_scopes_views_and_excel(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(12));
        $admin = User::create(['name' => 'Admin', 'email' => 'admin-service@example.test',
            'password' => bcrypt('test'), 'role' => User::ADMIN, 'verified' => true]);
        \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'export-nwc-reports', 'guard_name' => 'web'], [
            'permission_group_id' => DB::table('permission_groups')->value('id'),
        ]);
        $admin->givePermissionTo('export-nwc-reports');
        $this->actingAs($admin);
        DB::table('currencies')->where('code', 'USD')->update(['default' => 1]);
        $id = $this->payment('LOCAL-ONE', 'local');
        foreach (['cash_payment' => 30, 'airtel' => 70] as $method => $amount) {
            DB::table('shipment_payment_receipts')->insert(['shipment_id' => $id,
                'receipt_number' => 'LOCAL-ONE-'.$method, 'status' => 'active', 'method_of_payment' => $method, 'currency' => 'ZMW', 'amount' => $amount, 'refunded' => false]);
        }
        $this->payment('LEGACY-ONE', null, 'sea');
        Transxn::where('shipment_id', $id)->update(['created_at' => now()->subMinute(), 'refunded_at' => now(), 'refunded_amount' => 10]);
        $filters = ['shipment_service' => 'local', 'payment_channel' => 'offline'];
        $service = app(NwcReportService::class);
        $staff = User::create(['name' => 'Staff', 'email' => 'staff-service@example.test',
            'password' => bcrypt('test'), 'role' => User::STAFF]);
        $this->assertCount(0, $service->getReportData($filters, $staff));
        $this->assertCount(2, $service->getReportData([], $admin));
        $rows = $service->getReportData($filters, $admin, 1);
        $summary = $service->summarize($rows, now(), now());
        $this->assertSame(1, $summary['service_totals']['local']['rows']);
        $this->assertEquals(100, $summary['service_totals']['local']['bill_kwacha']);
        $this->assertSame(1, $summary['channel_totals']['offline']['rows']);
        $this->assertEquals(100, $summary['channel_totals']['offline']['bill_kwacha']);
        Storage::fake('local');
        $export = $service->generateExcel($rows, $summary);
        $sheet = IOFactory::load(Storage::disk('local')->path($export['path']))->getActiveSheet();
        $this->assertSame('Local delivery', $sheet->getCell('T2')->getValue());
        $this->assertSame('Offline', $sheet->getCell('U2')->getValue());
        $this->assertCount(0, $service->getReportData(['payment_channel' => 'online'], $admin));
        $this->get(route('reports.nwc.index', $filters))->assertOk()->assertSee('LOCAL-ONE')->assertDontSee('LEGACY-ONE')
            ->assertSee('shipment_service=local')->assertSee('payment_channel=offline');
        $this->get(route('transxn.index', $filters))->assertOk()->assertSee('LOCAL-ONE')->assertDontSee('LEGACY-ONE')
            ->assertViewHas('refundedTotals', fn ($totals) => $totals['todate'] > 0);
        $this->get(route('transxn.index', ['shipment_service' => 'international']))->assertOk()
            ->assertSee('LEGACY-ONE')->assertDontSee('LOCAL-ONE')
            ->assertViewHas('refundedTotals', fn ($totals) => $totals['todate'] == 0);
        $this->getJson(route('reports.nwc.index', ['payment_channel' => 'airtel']))->assertStatus(422);
        $this->getJson(route('transxn.index', ['reconciliation' => 'bad']))->assertStatus(422);
        $this->getJson(route('reports.nwc.index', ['shipment_service' => 'invalid']))->assertStatus(422);
    }
}
