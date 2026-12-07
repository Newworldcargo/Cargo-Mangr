<?php

namespace Tests\Feature;

use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Billing\Services\InvoiceLedger;
use Modules\Zra\Services\FiscalPreparation;
use Modules\Zra\Services\SubmissionWorkflow;
use Tests\TestCase;

/** Transport tests use a frozen outbox fixture; payload construction is tested separately. */
class ZraSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private int $submission;
    private int $document;
    private int $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000001_create_zra_preparation_tables.php');
        require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000002_create_zra_submission_outbox.php');
        if (!\Illuminate\Support\Facades\Schema::hasTable('zra_devices')) (new \CreateZraPreparationTables)->up();
        if (!\Illuminate\Support\Facades\Schema::hasTable('zra_submissions')) (new \CreateZraSubmissionOutbox)->up();
        $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->registerCommand($this->app->make(\Modules\Zra\Console\DispatchSubmissions::class));
        config(['zra.enabled'=>true, 'zra.submissions_enabled'=>true, 'zra.capture_enabled'=>false,
            'zra.environment'=>'sandbox', 'zra.base_url'=>'https://vsdc.example.test', 'zra.reconciliation_delay_seconds'=>300]);
        $this->actor = User::create(['name'=>'Fiscal transport tester', 'email'=>'transport@example.test', 'role'=>User::ADMIN, 'password'=>bcrypt('test')]);
        $ledger = app(InvoiceLedger::class);
        $this->invoice = $ledger->createDraft(['request_key'=>(string) Str::uuid(), 'client_id'=>1, 'branch_id'=>1,
            'currency'=>'ZMW', 'issue_date'=>'2026-11-12', 'due_date'=>'2026-11-30',
            'customer_snapshot'=>['name'=>'Test customer'], 'issuer_snapshot'=>['name'=>'Test company'],
            'items'=>[['description'=>'Freight', 'quantity'=>'1', 'unit_price'=>'100']]], $this->actor->id);
        $ledger->issue($this->invoice, $this->actor->id);
        $this->document = app(FiscalPreparation::class)->invoice($this->invoice, (string) Str::uuid(), $this->actor);
        $device = DB::table('zra_devices')->insertGetId(['branch_id'=>1, 'environment'=>'sandbox', 'tpin'=>'1000000000',
            'bhf_id'=>'000', 'serial_number'=>'SANDBOX-TEST', 'sdc_id'=>'TEST-SDC', 'state'=>'initialized', 'created_at'=>now(), 'updated_at'=>now()]);
        $payload = json_encode(['tpin'=>'1000000000', 'bhfId'=>'000', 'cisInvcNo'=>'TEST-001']);
        $this->submission = DB::table('zra_submissions')->insertGetId(['document_id'=>$this->document, 'device_id'=>$device,
            'created_by'=>$this->actor->id, 'environment'=>'sandbox', 'cis_invoice_number'=>'TEST-001', 'endpoint'=>'https://vsdc.example.test',
            'payload'=>Crypt::encryptString($payload), 'payload_hash'=>hash('sha256', $payload), 'options_hash'=>hash('sha256','[]'),
            'state'=>'queued', 'attempts'=>0, 'queued_at'=>now(), 'created_at'=>now(), 'updated_at'=>now()]);
        DB::table('zra_documents')->where('id', $this->document)->update(['state'=>'queued']);
    }

    private function accepted(array $overrides = []): array
    {
        return ['resultCd'=>'000', 'data'=>array_merge(['rcptNo'=>123, 'sdcId'=>'TEST-SDC', 'rcptSign'=>'test-signature',
            'intrlData'=>'test-data', 'mrcNo'=>'TEST-MACHINE', 'vsdcRcptPbctDate'=>'20261112120000', 'qrCodeUrl'=>'https://sandboxportal.zra.org.zm/verify/test',
            'cisInvcNo'=>'TEST-001'], $overrides)];
    }

    private function row(): object { return DB::table('zra_submissions')->find($this->submission); }

    public function test_acceptance_is_encrypted_and_duplicate_jobs_do_not_resend_or_mark_paid(): void
    {
        Http::fake(['*'=>Http::response($this->accepted())]);
        $service = app(SubmissionWorkflow::class);
        $service->send($this->submission);
        $service->send($this->submission);
        $service->reconcile($this->submission, $this->actor);
        Http::assertSentCount(1);
        $this->assertSame('accepted', $this->row()->state);
        $this->assertSame(1, (int) $this->row()->attempts);
        $this->assertStringNotContainsString('test-signature', $this->row()->response);
        $this->assertSame('123', DB::table('zra_documents')->find($this->document)->receipt_number);
        $this->assertSame('issued', DB::table('billing_invoices')->find($this->invoice)->status);
        $this->assertSame(0, DB::table('billing_payments')->count());
        $this->assertSame(1, DB::table('zra_document_events')->where('event','fiscal_accepted')->count());
    }

    public function test_lost_response_is_reconciled_without_resending(): void
    {
        Http::fake(['*/saveSales'=>Http::response('unavailable', 504), '*/selectInvoice'=>Http::response($this->accepted())]);
        $service = app(SubmissionWorkflow::class);
        $service->send($this->submission);
        $service->send($this->submission);
        $this->assertSame('uncertain', $this->row()->state);
        try { $service->retry($this->submission, $this->actor); $this->fail('Blind retry permitted'); }
        catch (DomainException $error) { $this->assertStringContainsString('Reconcile', $error->getMessage()); }
        $service->reconcile($this->submission, $this->actor);
        $this->assertSame('accepted', $this->row()->state);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/selectInvoice') && $request['cisInvcNo']==='TEST-001');
    }

    /** @dataProvider invoiceNotFoundCodes */
    public function test_not_found_requires_delay_then_retries_same_frozen_request(string $code): void
    {
        Http::fake(['*/saveSales'=>Http::sequence()->push(['resultCd'=>'999'])->push($this->accepted()),
            '*/selectInvoice'=>Http::response(['resultCd'=>$code])]);
        $service = app(SubmissionWorkflow::class);
        $originalPayload = $this->row()->payload;
        $service->send($this->submission);
        try { $service->reconcile($this->submission, $this->actor); $this->fail('Early retry permitted'); }
        catch (DomainException $error) { $this->assertSame('uncertain', $this->row()->state); }
        DB::table('zra_submissions')->where('id',$this->submission)->update(['sent_at'=>now()->subMinutes(6)]);
        $service->reconcile($this->submission, $this->actor);
        $this->assertSame('retryable', $this->row()->state);
        $service->retry($this->submission, $this->actor);
        $this->assertSame($originalPayload, $this->row()->payload);
        $service->send($this->submission);
        $this->assertSame('accepted', $this->row()->state);
        $this->assertSame(2, (int) $this->row()->attempts);
    }

    public static function invoiceNotFoundCodes(): array
    {
        return [['001'], ['930']];
    }

    public function test_upstream_lookup_connection_failure_never_allows_retry(): void
    {
        Http::fake(['*/saveSales'=>Http::response('unavailable', 504),
            '*/selectInvoice'=>Http::response(['resultCd'=>'894'])]);
        $service = app(SubmissionWorkflow::class);
        $service->send($this->submission);
        DB::table('zra_submissions')->where('id', $this->submission)->update(['sent_at'=>now()->subMinutes(6)]);

        try {
            $service->reconcile($this->submission, $this->actor);
            $this->fail('Unreachable fiscal lookup was treated as not found');
        } catch (DomainException $error) {
            $this->assertSame('uncertain', $this->row()->state);
        }
        Http::assertSentCount(2);
    }

    public function test_not_found_with_receipt_data_never_allows_retry(): void
    {
        Http::fake(['*/selectInvoice'=>Http::response(['resultCd'=>'001', 'data'=>$this->accepted()['data']])]);
        DB::table('zra_submissions')->where('id', $this->submission)->update(['state'=>'uncertain', 'sent_at'=>now()->subMinutes(6)]);
        try {
            app(SubmissionWorkflow::class)->reconcile($this->submission, $this->actor);
            $this->fail('A contradictory response authorized a retry');
        } catch (DomainException $error) {
            $this->assertSame('uncertain', $this->row()->state);
        }
        Http::assertSentCount(1);
    }

    public function test_lookup_requires_reference_but_save_sales_can_omit_it(): void
    {
        $response = $this->accepted();
        unset($response['data']['cisInvcNo']);
        Http::fake(['*/saveSales'=>Http::response($response), '*/selectInvoice'=>Http::response($response)]);
        DB::table('zra_submissions')->where('id', $this->submission)->update(['state'=>'uncertain']);
        $service = app(SubmissionWorkflow::class);
        try {
            $service->reconcile($this->submission, $this->actor);
            $this->fail('Lookup accepted a receipt without the invoice reference');
        } catch (DomainException $error) {
            $this->assertSame('uncertain', $this->row()->state);
            $this->assertNull(DB::table('zra_documents')->find($this->document)->receipt_number);
        }
        DB::table('zra_submissions')->where('id', $this->submission)->update(['state'=>'queued']);
        $service->send($this->submission);
        $this->assertSame('accepted', $this->row()->state);
    }

    /** @dataProvider invalidConfirmations */
    public function test_invalid_confirmation_remains_held(array $changes): void
    {
        Http::fake(['*'=>Http::response($this->accepted($changes))]);
        app(SubmissionWorkflow::class)->send($this->submission);
        $this->assertSame('uncertain', $this->row()->state);
        $this->assertNull(DB::table('zra_documents')->find($this->document)->receipt_number);
    }

    public static function invalidConfirmations(): array
    {
        return [[['sdcId'=>'OTHER']], [['cisInvcNo'=>'OTHER']], [['rcptSign'=>'']], [['rcptNo'=>0]],
            [['mrcNo'=>null]], [['vsdcRcptPbctDate'=>'20260230120000']], [['rcptNo'=>'1234567890123456']],
            [['qrCodeUrl'=>'https://sandboxportal.zra.org.zm/invalid path']],
            [['qrCodeUrl'=>'https://zra.org.zm.evil.test/x']], [['qrCodeUrl'=>'javascript:alert(1)']]];
    }

    /** @dataProvider blockedConfigurations */
    public function test_disabled_or_changed_configuration_never_sends(array $settings): void
    {
        Http::fake();
        config($settings);
        try { app(SubmissionWorkflow::class)->send($this->submission); $this->fail('Unsafe send permitted'); }
        catch (DomainException $error) { Http::assertNothingSent(); $this->assertSame('queued', $this->row()->state); }
    }

    public static function blockedConfigurations(): array
    {
        return [[['zra.enabled'=>false]], [['zra.submissions_enabled'=>false]], [['zra.environment'=>'production']],
            [['zra.enabled'=>false, 'zra.base_url'=>'https://different.example.test']]];
    }

    public function test_corrupted_payload_never_sends(): void
    {
        Http::fake();
        DB::table('zra_submissions')->where('id',$this->submission)->update(['payload_hash'=>str_repeat('0',64)]);
        app(SubmissionWorkflow::class)->send($this->submission);
        Http::assertNothingSent();
        $this->assertSame('blocked', $this->row()->state);
    }

    public function test_changed_device_taxpayer_blocks_the_frozen_request(): void
    {
        Http::fake();
        DB::table('zra_devices')->where('id', $this->row()->device_id)->update(['tpin'=>'1000000001']);
        app(SubmissionWorkflow::class)->send($this->submission);
        Http::assertNothingSent();
        $this->assertSame('blocked', $this->row()->state);
        $this->assertSame(0, (int) $this->row()->attempts);
    }

    public function test_invoice_voided_after_enqueue_is_not_sent(): void
    {
        Http::fake();
        DB::table('billing_invoices')->where('id', $this->invoice)->update(['status'=>'void']);
        app(SubmissionWorkflow::class)->send($this->submission);
        Http::assertNothingSent();
        $this->assertSame('blocked', $this->row()->state);
        $this->assertSame(0, (int) $this->row()->attempts);
    }

    public function test_dead_worker_is_held_without_resubmission(): void
    {
        Http::fake();
        DB::table('zra_submissions')->where('id',$this->submission)->update(['state'=>'sending','sent_at'=>now()->subMinutes(6)]);
        $service = app(SubmissionWorkflow::class);
        $this->assertSame(1, $service->recoverStale());
        $service->send($this->submission);
        $this->assertSame('uncertain', $this->row()->state);
        Http::assertNothingSent();
    }

    public function test_late_confirmation_stops_an_already_authorized_retry(): void
    {
        $service = app(SubmissionWorkflow::class);
        Http::fake(function ($request) use ($service) {
            if (str_ends_with($request->url(), '/selectInvoice')) return Http::response(['resultCd'=>'001']);
            DB::table('zra_submissions')->where('id', $this->submission)->update(['sent_at'=>now()->subMinutes(6)]);
            $this->assertSame(1, $service->recoverStale());
            $service->reconcile($this->submission, $this->actor);
            $service->retry($this->submission, $this->actor);
            $this->assertSame('queued', $this->row()->state);
            return Http::response($this->accepted());
        });
        $service->send($this->submission);
        $service->send($this->submission);
        $this->assertSame('accepted', $this->row()->state);
        $this->assertSame(1, (int) $this->row()->attempts);
        Http::assertSentCount(2);
    }

    public function test_dispatcher_uses_durable_queue_and_does_not_duplicate_recent_dispatch(): void
    {
        Http::fake();
        \Illuminate\Support\Facades\Queue::fake();
        config(['zra.queue_connection'=>'database', 'zra.queue'=>'zra']);
        $this->artisan(\Modules\Zra\Console\DispatchSubmissions::class)->assertExitCode(0);
        $this->artisan(\Modules\Zra\Console\DispatchSubmissions::class)->assertExitCode(0);
        \Illuminate\Support\Facades\Queue::assertPushed(\Modules\Zra\Jobs\SubmitFiscalDocument::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushedOn('zra', \Modules\Zra\Jobs\SubmitFiscalDocument::class);
        $this->assertNotNull($this->row()->dispatched_at);
        Http::assertNothingSent();
    }

    public function test_dispatcher_refuses_synchronous_queue(): void
    {
        Http::fake();
        \Illuminate\Support\Facades\Queue::fake();
        config(['zra.queue_connection'=>'sync']);
        $this->artisan(\Modules\Zra\Console\DispatchSubmissions::class)->assertExitCode(1);
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $this->assertNull($this->row()->dispatched_at);
        Http::assertNothingSent();
    }

    public function test_each_response_and_retry_remains_in_encrypted_evidence(): void
    {
        Http::fake(['*/saveSales'=>Http::sequence()->push(['resultCd'=>'999','resultMsg'=>'private detail'])->push($this->accepted()),
            '*/selectInvoice'=>Http::response(['resultCd'=>'930'])]);
        $service = app(SubmissionWorkflow::class);
        $service->send($this->submission);
        DB::table('zra_submissions')->where('id',$this->submission)->update(['sent_at'=>now()->subMinutes(6)]);
        $service->reconcile($this->submission,$this->actor);
        $service->retry($this->submission,$this->actor);
        $service->send($this->submission);
        $rows=DB::table('zra_submission_evidence')->where('submission_id',$this->submission)->orderBy('id')->get();
        $this->assertSame(['send','lookup','retry','send','confirmation'],$rows->pluck('operation')->all());
        $this->assertSame(['unconfirmed','not_found','authorized','accepted','accepted'],$rows->pluck('outcome')->all());
        $this->assertSame('999',$rows[0]->result_code);
        $this->assertStringNotContainsString('private detail',$rows[0]->response);
        $this->assertStringContainsString('private detail',Crypt::decryptString($rows[0]->response));
        $this->assertSame($rows[0]->request_hash,$rows[3]->request_hash);
        $this->assertSame($this->actor->id,(int)$rows[2]->actor_id);
        $this->assertNotNull($rows[3]->finished_at);
    }

    public function test_malformed_response_is_retained_and_does_not_claim_acceptance(): void
    {
        Http::fake(['*'=>Http::response('<html>gateway failure</html>',502)]);
        app(SubmissionWorkflow::class)->send($this->submission);
        $row=DB::table('zra_submission_evidence')->first();
        $this->assertSame(502,(int)$row->http_status);
        $this->assertSame('unconfirmed',$row->outcome);
        $this->assertSame('<html>gateway failure</html>',Crypt::decryptString($row->response));
        $this->assertSame('uncertain',$this->row()->state);
    }

    public function test_blocked_work_is_not_repeated_until_authorized_after_correction(): void
    {
        Http::fake(['*'=>Http::response($this->accepted())]);
        config(['zra.base_url'=>'https://wrong.example.test']);
        $service=app(SubmissionWorkflow::class);
        $service->send($this->submission);
        $service->send($this->submission);
        $this->assertSame('blocked',$this->row()->state);
        Http::assertNothingSent();
        $this->assertSame(1,DB::table('zra_submission_evidence')->count());
        config(['zra.base_url'=>'https://vsdc.example.test']);
        $service->retry($this->submission,$this->actor);
        $service->send($this->submission);
        $this->assertSame('accepted',$this->row()->state);
    }

    public function test_attempt_limit_prevents_endless_reprompts(): void
    {
        Http::fake();
        DB::table('zra_submissions')->where('id',$this->submission)->update(['attempts'=>5]);
        $service=app(SubmissionWorkflow::class);
        $service->send($this->submission);
        $this->assertSame('blocked',$this->row()->state);
        try {$service->retry($this->submission,$this->actor);$this->fail('Limit bypassed');}
        catch(DomainException $e){$this->assertStringContainsString('limit',$e->getMessage());}
        Http::assertNothingSent();
    }

    public function test_lookup_serializes_repeated_clicks_and_worker_failure_is_visible(): void
    {
        DB::table('zra_submissions')->where('id',$this->submission)->update(['state'=>'uncertain','sent_at'=>now()->subMinutes(6)]);
        $service=app(SubmissionWorkflow::class);
        Http::fake(function () use ($service) {
            try {$service->reconcile($this->submission,$this->actor);$this->fail('Concurrent lookup permitted');}
            catch(DomainException $e){$this->assertStringContainsString('already running',$e->getMessage());}
            $service->jobFailed($this->submission);
            $this->assertSame('checking', $this->row()->state);
            return Http::response($this->accepted());
        });
        $service->reconcile($this->submission,$this->actor);
        Http::assertSentCount(1);
        $this->assertSame('accepted',$this->row()->state);
        $service->jobFailed($this->submission);
        $this->assertSame('accepted',$this->row()->state);
    }

    public function test_interrupted_lookup_is_recovered_without_automatic_resend(): void
    {
        Http::fake();
        DB::table('zra_submissions')->where('id',$this->submission)->update(['state'=>'checking','checking_at'=>now()->subMinutes(6)]);
        $service=app(SubmissionWorkflow::class);
        $this->assertSame(1,$service->recoverStale());
        $this->assertSame(0,$service->recoverStale());
        $this->assertSame('uncertain',$this->row()->state);
        $service->send($this->submission);
        Http::assertNothingSent();
        $this->assertSame('recovery',DB::table('zra_submission_evidence')->value('operation'));
    }

    public function test_failed_job_marks_unconfirmed_attempt_for_manual_reconciliation(): void
    {
        Http::fake();
        DB::table('zra_submissions')->where('id',$this->submission)->update(['state'=>'sending','sent_at'=>now()]);
        (new \Modules\Zra\Jobs\SubmitFiscalDocument($this->submission))->failed(new \RuntimeException('private error'));
        $this->assertSame('uncertain',$this->row()->state);
        $row=DB::table('zra_submission_evidence')->first();
        $this->assertSame('failed',$row->outcome);
        $this->assertStringNotContainsString('private error',$row->message);
        Http::assertNothingSent();
    }

    public function test_same_fiscal_receipt_cannot_accept_two_documents(): void
    {
        $other=(array)DB::table('zra_documents')->find($this->document);
        unset($other['id']);
        $other['source_key']='test-other-document';
        $other['request_key']=(string)Str::uuid();
        $other['state']='accepted';
        $other['sdc_id']='TEST-SDC';
        $other['receipt_number']='123';
        DB::table('zra_documents')->insert($other);
        Http::fake(['*'=>Http::response($this->accepted())]);
        app(SubmissionWorkflow::class)->send($this->submission);
        $this->assertSame('uncertain',$this->row()->state);
        $this->assertNull(DB::table('zra_documents')->find($this->document)->receipt_number);
        $this->assertSame('000',DB::table('zra_submission_evidence')->value('result_code'));
        $this->assertSame('unconfirmed',DB::table('zra_submission_evidence')->value('outcome'));
    }

    public function test_queue_outage_keeps_request_and_delays_next_dispatch(): void
    {
        Http::fake();
        config(['zra.queue_connection'=>'database']);
        \Illuminate\Support\Facades\Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('private queue credentials'));
        $this->artisan(\Modules\Zra\Console\DispatchSubmissions::class)->assertExitCode(1);
        $this->artisan(\Modules\Zra\Console\DispatchSubmissions::class)->assertExitCode(0);
        $this->assertSame('queued',$this->row()->state);
        $this->assertSame(0,(int)$this->row()->attempts);
        $this->assertNotNull($this->row()->dispatched_at);
        $evidence=DB::table('zra_submission_evidence')->first();
        $this->assertSame('failed',$evidence->outcome);
        $this->assertStringNotContainsString('private queue credentials',$evidence->message);
        Http::assertNothingSent();
    }

    public function test_connection_timeout_has_evidence_but_never_claims_a_failed_sale(): void
    {
        Http::fake(function () { throw new \Illuminate\Http\Client\ConnectionException('private network detail'); });
        $service=app(SubmissionWorkflow::class);
        $service->send($this->submission);
        $service->send($this->submission);
        $this->assertSame('uncertain',$this->row()->state);
        $this->assertSame(1,(int)$this->row()->attempts);
        $entry=DB::table('zra_submission_evidence')->first();
        $this->assertSame('unconfirmed',$entry->outcome);
        $this->assertNull($entry->http_status);
        $this->assertNull($entry->response);
        $this->assertStringNotContainsString('private network detail',$entry->message);
    }
}
