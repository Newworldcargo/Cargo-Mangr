<?php

namespace Tests\Feature;

use DomainException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;
use Modules\Billing\Services\InvoiceLedger;
use Modules\Zra\Services\FiscalPreparation;
use PHPUnit\Framework\TestCase;

/** Isolated SQLite coverage; never bootstraps the deployed application's database. */
class ZraBillingIntegrationTest extends TestCase
{
    private $db;
    private $app;
    private $previousContainer;
    private $previousFacade;
    private $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $capsule = new Manager();
        $capsule->addConnection(['driver'=>'sqlite', 'database'=>':memory:']);
        $this->db = $capsule->getConnection();
        $this->app = $capsule->getContainer();
        $this->app->instance('db', $capsule->getDatabaseManager());
        $this->app->instance('config', new Repository(['database'=>['default'=>'default', 'connections'=>['default'=>['driver'=>'sqlite', 'database'=>':memory:']]], 'zra'=>['capture_enabled'=>false]]));
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        require_once __DIR__.'/../../Modules/Billing/Database/Migrations/2026_10_19_000001_create_billing_ledger.php';
        (new \CreateBillingLedger())->up();
        require_once __DIR__.'/../../Modules/Billing/Database/Migrations/2026_10_19_000002_add_sales_documents.php';
        (new \AddSalesDocuments())->up();
        require_once __DIR__.'/../../Modules/Billing/Database/Migrations/2026_10_20_000001_add_sales_shipment_details.php';
        (new \AddSalesShipmentDetails())->up();
        require_once __DIR__.'/../../Modules/Billing/Database/Migrations/2026_10_20_000002_extend_sales_invoicing.php';
        (new \ExtendSalesInvoicing())->up();
        $this->db->getSchemaBuilder()->create('zra_documents', function ($table) {
            $table->increments('id');
            $table->unsignedBigInteger('invoice_id');
            $table->string('kind');
            $table->string('state');
        });
        $this->ledger = new InvoiceLedger($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->disconnect();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function draft(): int
    {
        return $this->ledger->createDraft([
            'request_key'=>'00000000-0000-4000-8000-000000000001',
            'client_id'=>7, 'branch_id'=>2, 'currency'=>'ZMW',
            'issue_date'=>'2026-01-01', 'due_date'=>'2026-01-31',
            'customer_snapshot'=>['name'=>'Customer'], 'issuer_snapshot'=>['name'=>'Company'],
            'items'=>[['description'=>'Delivery', 'quantity'=>'1', 'unit_price'=>'100']],
        ], 3);
    }

    private function capture(bool $fail = false): object
    {
        $service = new class($this->db, $fail) {
            public $calls = 0;
            private $db;
            private $fail;
            public function __construct($db, $fail) { $this->db = $db; $this->fail = $fail; }
            public function captureIssued(int $id, int $actor): ?int
            {
                $this->calls++;
                TestCase::assertGreaterThan(0, $this->db->transactionLevel());
                TestCase::assertSame(3, $actor);
                TestCase::assertSame('issued', $this->db->table('billing_invoices')->find($id)->status);
                $fiscalId = $this->db->table('zra_documents')->insertGetId(['invoice_id'=>$id, 'kind'=>'invoice', 'state'=>'prepared']);
                if ($this->fail) throw new DomainException('Capture failed');
                return $fiscalId;
            }
        };
        $this->app->instance(FiscalPreparation::class, $service);
        return $service;
    }

    public function test_disabled_capture_does_not_invoke_service(): void
    {
        $capture = $this->capture();
        $this->ledger->issue($this->draft(), 3);
        $this->assertSame(0, $capture->calls);
    }

    public function test_issue_captures_once_inside_transaction(): void
    {
        $capture = $this->capture();
        $this->app['config']->set('zra.capture_enabled', true);
        $id = $this->draft();
        $first = $this->ledger->issue($id, 3);
        $this->assertSame($first->number, $this->ledger->issue($id, 3)->number);
        $this->assertSame(1, $capture->calls);
        $this->assertSame(1, $this->db->table('zra_documents')->count());
    }

    public function test_capture_failure_rolls_back_issue_sequence_and_fiscal_record(): void
    {
        $this->capture(true);
        $this->app['config']->set('zra.capture_enabled', true);
        $id = $this->draft();
        try {
            $this->ledger->issue($id, 3);
            $this->fail('Expected capture failure');
        } catch (DomainException $error) {
            $this->assertSame('Capture failed', $error->getMessage());
            $this->assertSame('draft', $this->db->table('billing_invoices')->find($id)->status);
            $this->assertSame(0, $this->db->table('billing_sequences')->count());
            $this->assertSame(0, $this->db->table('zra_documents')->count());
            $this->assertSame(1, $this->db->table('billing_events')->count());
        }
    }

    public function test_capture_cannot_use_another_connection(): void
    {
        $capture = $this->capture();
        $this->app['config']->set('zra.capture_enabled', true);
        $this->app['config']->set('database.connections.other', ['driver'=>'sqlite', 'database'=>':memory:']);
        $this->app['db']->setDefaultConnection('other');
        $id = $this->draft();
        try {
            $this->ledger->issue($id, 3);
            $this->fail('Expected connection mismatch');
        } catch (DomainException $error) {
            $this->assertStringContainsString('database connection', $error->getMessage());
            $this->assertSame(0, $capture->calls);
            $this->assertSame('draft', $this->db->table('billing_invoices')->find($id)->status);
        }
    }

    /** @dataProvider capturedStates */
    public function test_captured_invoice_cannot_be_voided_when_capture_disabled(string $state): void
    {
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->db->table('zra_documents')->insert(['invoice_id'=>$id, 'kind'=>'invoice', 'state'=>$state]);
        try {
            $this->ledger->void($id, 3, 'Wrong invoice');
            $this->fail('Captured invoice was voided');
        } catch (DomainException $error) {
            $this->assertStringContainsString('credit adjustment', $error->getMessage());
            $this->assertSame('issued', $this->db->table('billing_invoices')->find($id)->status);
            $this->assertSame(2, $this->db->table('billing_events')->count());
        }
    }

    public static function capturedStates(): array
    {
        return [['prepared'], ['accepted'], ['pending'], ['rejected']];
    }

    public function test_draft_void_is_unaffected(): void
    {
        $id = $this->draft();
        $this->ledger->void($id, 3, 'Wrong draft');
        $this->assertSame('void', $this->db->table('billing_invoices')->find($id)->status);
    }

    public function test_issued_invoice_without_fiscal_schema_can_be_voided(): void
    {
        $this->db->getSchemaBuilder()->drop('zra_documents');
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->ledger->void($id, 3, 'Wrong invoice');
        $this->assertSame('void', $this->db->table('billing_invoices')->find($id)->status);
    }
    /** @dataProvider presentationStates */
    public function test_fiscal_identifiers_are_only_rendered_after_acceptance(?string $state, string $environment = 'production'): void
    {
        $this->app->instance(\Modules\Zra\Services\FiscalPresentation::class, new class($state, $environment) {
            private $state;
            private $environment;
            public function __construct($state, $environment) { $this->state = $state; $this->environment = $environment; }
            public function forInvoice(int $id): ?array
            {
                return $this->state === null ? null : [
                    'state'=>$this->state, 'environment'=>$this->environment, 'sdc_id'=>'SDC-SECRET', 'receipt_number'=>'RECEIPT-SECRET',
                    'signature'=>'<script>signature</script>', 'qr_url'=>'javascript:alert(1)',
                ];
            }
        });
        $compiler = new \Illuminate\View\Compilers\BladeCompiler(new \Illuminate\Filesystem\Filesystem(), sys_get_temp_dir());
        $source = file_get_contents(__DIR__.'/../../Modules/Billing/Resources/views/fiscal-document.blade.php');
        $compiled = $compiler->compileString($source);
        $document = (object) ['id'=>1];
        $__env = new \Illuminate\View\Factory(
            new \Illuminate\View\Engines\EngineResolver(),
            new \Illuminate\View\FileViewFinder(new \Illuminate\Filesystem\Filesystem(), []),
            new \Illuminate\Events\Dispatcher($this->app)
        );
        ob_start();
        try { eval('?>'.$compiled); $html = ob_get_contents(); }
        finally { ob_end_clean(); }
        $this->assertStringNotContainsString('TAX INVOICE', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        if ($state === 'accepted') {
            $this->assertStringContainsString($environment === 'production' ? 'Accepted fiscal document' : 'Sandbox - not a tax invoice', $html);
            $this->assertStringContainsString('SDC-SECRET', $html);
            $this->assertStringContainsString('RECEIPT-SECRET', $html);
            $this->assertStringContainsString('&lt;script&gt;', $html);
        } else {
            $this->assertStringNotContainsString('SDC-SECRET', $html);
            $this->assertStringNotContainsString('RECEIPT-SECRET', $html);
            $this->assertStringNotContainsString('Accepted fiscal document', $html);
        }
    }

    public static function presentationStates(): array
    {
        return [[null], ['prepared'], ['pending'], ['rejected'], ['accepted'], ['accepted', 'sandbox']];
    }

    private function creditSchema(): void
    {
        $this->db->getSchemaBuilder()->table('zra_documents', function ($table) {
            $table->unsignedBigInteger('original_id')->nullable();
            $table->unsignedBigInteger('branch_id')->default(2);
            $table->unsignedBigInteger('created_by')->default(3);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->char('currency', 3)->default('ZMW');
            $table->string('environment')->default('sandbox');
        });
        require_once __DIR__.'/../../Modules/Zra/Database/Migrations/2026_11_12_000003_create_billing_fiscal_credits.php';
        (new \CreateBillingFiscalCredits())->up();
    }

    private function credit(int $invoiceId, int $amount, string $environment = 'production'): object
    {
        $original = $this->db->table('zra_documents')->where('invoice_id', $invoiceId)->where('kind', 'invoice')->first();
        $originalId = $original ? $original->id : $this->db->table('zra_documents')->insertGetId([
            'invoice_id'=>$invoiceId, 'kind'=>'invoice', 'state'=>'accepted', 'environment'=>$environment, 'total_minor'=>10000,
        ]);
        $id = $this->db->table('zra_documents')->insertGetId([
            'invoice_id'=>$invoiceId, 'kind'=>'credit_note', 'state'=>'accepted', 'environment'=>$environment,
            'original_id'=>$originalId, 'total_minor'=>$amount,
        ]);
        return $this->db->table('zra_documents')->find($id);
    }

    private function post(object $document): void
    {
        $this->db->transaction(function () use ($document) {
            (new \Modules\Zra\Services\CreditLedger())->applyAccepted($document);
        });
    }

    private function paymentInput(int $amount, int $key = 2): array
    {
        return ['request_key'=>sprintf('00000000-0000-4000-8000-%012d', $key),
            'amount'=>number_format($amount / 100, 2, '.', ''), 'currency'=>'ZMW', 'method'=>'cash', 'paid_on'=>'2026-01-02'];
    }

    /** @dataProvider creditCases */
    public function test_accepted_credits_allocate_once_without_refunds(int $paid, int $credit, int $due, int $excess, string $status): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        if ($paid) $this->ledger->recordPayment($id, $this->paymentInput($paid), 3);
        $paymentsBefore = $this->db->table('billing_payments')->get()->toArray();
        $document = $this->credit($id, $credit);
        $this->post($document);
        $this->post($document);
        $summary = $this->ledger->summary($id, '2026-02-01');
        $this->assertSame(10000, $summary['total_minor']);
        $this->assertSame($paid, $summary['paid_minor']);
        $this->assertSame($credit, $summary['credited_minor']);
        $this->assertSame($due, $summary['balance_minor']);
        $this->assertSame($excess, $summary['credit_balance_minor']);
        $this->assertSame($status, $summary['status']);
        $this->assertSame($due > 0, $summary['overdue']);
        $this->assertSame(1, $this->db->table('billing_fiscal_credits')->count());
        $this->assertSame(1, $this->db->table('billing_events')->where('event', 'fiscal_credit_applied')->count());
        $this->assertEquals($paymentsBefore, $this->db->table('billing_payments')->get()->toArray());
        if ($paid) $this->assertEquals($paymentsBefore[0], $this->ledger->recordPayment($id, $this->paymentInput($paid), 3));
    }

    public static function creditCases(): array
    {
        return [
            'full unpaid'=>[0, 10000, 0, 0, 'paid'],
            'partial unpaid'=>[0, 3000, 7000, 0, 'issued'],
            'partial paid'=>[4000, 3000, 3000, 0, 'partially_paid'],
            'settles partial'=>[4000, 6000, 0, 0, 'paid'],
            'excess partial'=>[4000, 8000, 0, 2000, 'paid'],
            'paid full credit'=>[10000, 10000, 0, 10000, 'paid'],
            'paid partial credit'=>[10000, 3000, 0, 3000, 'paid'],
        ];
    }

    public function test_payments_respect_credits_and_keep_original_receipt_balance_semantics(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->post($this->credit($id, 3000));
        try {
            $this->ledger->recordPayment($id, $this->paymentInput(7001), 3);
            $this->fail('Overpayment accepted');
        } catch (DomainException $error) {
            $this->assertStringContainsString('outstanding balance', $error->getMessage());
            $this->assertSame(0, $this->db->table('billing_payments')->count());
        }
        $receipt = $this->ledger->recordPayment($id, $this->paymentInput(7000), 3);
        $this->assertSame(3000, (int) $receipt->balance_after_minor);
        $summary = $this->ledger->summary($id, '2026-02-01');
        $this->assertSame(0, $summary['balance_minor']);
        $this->assertSame('paid', $summary['status']);
        $this->expectException(DomainException::class);
        $this->ledger->recordPayment($id, $this->paymentInput(1, 3), 3);
    }

    public function test_sandbox_acceptance_leaves_all_accounting_unchanged(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->ledger->recordPayment($id, $this->paymentInput(4000), 3);
        $before = $this->db->table('billing_invoices')->find($id);
        $summary = $this->ledger->summary($id, '2026-02-01');
        $events = $this->db->table('billing_events')->count();
        $sandbox = $this->credit($id, 10000, 'sandbox');
        // A supplied object's environment cannot override the persisted environment.
        $sandbox->environment = 'production';
        $this->post($sandbox);
        $this->assertEquals($before, $this->db->table('billing_invoices')->find($id));
        $this->assertSame($summary, $this->ledger->summary($id, '2026-02-01'));
        $this->assertSame($events, $this->db->table('billing_events')->count());
        $this->assertSame(0, $this->db->table('billing_fiscal_credits')->count());
        $this->assertSame(1, $this->db->table('billing_payments')->count());
    }

    public function test_multiple_credits_cannot_exceed_original_total(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->post($this->credit($id, 6000));
        $this->post($this->credit($id, 4000));
        try {
            $this->post($this->credit($id, 1));
            $this->fail('Excess credit posted');
        } catch (DomainException $error) {
            $this->assertSame(10000, $this->ledger->summary($id, '2026-02-01')['credited_minor']);
            $this->assertSame(2, $this->db->table('billing_fiscal_credits')->count());
        }
    }

    public function test_outer_acceptance_rollback_also_rolls_back_credit_posting(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $credit = $this->credit($id, 10000);
        $this->db->table('zra_documents')->where('id', $credit->id)->update(['state'=>'prepared']);
        try {
            $this->db->transaction(function () use ($credit) {
                $this->db->table('zra_documents')->where('id', $credit->id)->update(['state'=>'accepted']);
                (new \Modules\Zra\Services\CreditLedger())->applyAccepted($credit);
                throw new DomainException('Acceptance audit failed');
            });
        } catch (DomainException $error) {
            $this->assertSame('Acceptance audit failed', $error->getMessage());
        }
        $this->assertSame('prepared', $this->db->table('zra_documents')->find($credit->id)->state);
        $this->assertSame('issued', $this->db->table('billing_invoices')->find($id)->status);
        $this->assertSame(0, $this->db->table('billing_fiscal_credits')->count());
        $this->assertSame(0, $this->db->table('billing_events')->where('event', 'fiscal_credit_applied')->count());
    }

    /** @dataProvider invalidCredits */
    public function test_invalid_credit_never_posts(array $change): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $credit = $this->credit($id, 3000);
        $this->db->table('zra_documents')->where('id', $credit->id)->update($change);
        try {
            $this->post($credit);
            $this->fail('Invalid credit posted');
        } catch (DomainException $error) {
            $this->assertSame(0, $this->db->table('billing_fiscal_credits')->count());
            $this->assertSame(10000, $this->ledger->summary($id, '2026-02-01')['balance_minor']);
        }
    }

    public static function invalidCredits(): array
    {
        return [[['state'=>'prepared']], [['state'=>'rejected']], [['kind'=>'invoice']],
            [['currency'=>'USD']], [['branch_id'=>9]], [['original_id'=>999]],
            [['total_minor'=>0]], [['tax_minor'=>1]], [['environment'=>'unknown']]];
    }

    public function test_posting_requires_an_outer_acceptance_transaction(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $credit = $this->credit($id, 1000);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('acceptance transaction');
        (new \Modules\Zra\Services\CreditLedger())->applyAccepted($credit);
    }

    public function test_posting_audit_failure_cannot_leave_an_allocation_or_changed_status(): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $credit = $this->credit($id, 10000);
        $this->db->statement("CREATE TRIGGER reject_credit_audit BEFORE INSERT ON billing_events WHEN NEW.event = 'fiscal_credit_applied' BEGIN SELECT RAISE(ABORT, 'test audit failure'); END");
        $this->db->transaction(function () use ($credit, $id) {
            try {
                (new \Modules\Zra\Services\CreditLedger())->applyAccepted($credit);
                $this->fail('Expected posting audit failure');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame(0, $this->db->table('billing_fiscal_credits')->count());
                $this->assertSame('issued', $this->db->table('billing_invoices')->find($id)->status);
            }
        });
    }

    /** @dataProvider captureAuthorizationCases */
    public function test_auto_capture_uses_billing_issue_permission_and_branch_scope(bool $issuePermission, bool $branchAllowed): void
    {
        $this->db->getSchemaBuilder()->drop('zra_documents');
        require_once __DIR__.'/../../Modules/Zra/Database/Migrations/2026_11_12_000001_create_zra_preparation_tables.php';
        (new \CreateZraPreparationTables())->up();
        $this->db->getSchemaBuilder()->create('users', function ($table) {
            $table->increments('id');
            $table->integer('role');
        });
        $this->db->table('users')->insert(['id'=>3, 'role'=>\App\Models\User::STAFF]);
        $this->db->getSchemaBuilder()->create('branches', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->boolean('is_archived');
        });
        $this->db->table('branches')->insert(['id'=>2, 'name'=>'Test Lusaka', 'is_archived'=>false]);
        $this->app['config']->set('zra.sandbox_branch_name', 'Test Lusaka');
        $previousResolver = \Illuminate\Database\Eloquent\Model::getConnectionResolver();
        \Illuminate\Database\Eloquent\Model::setConnectionResolver($this->app['db']);
        $this->app->instance('modules', new class {
            public function find($name) { return new class { public function isEnabled() { return true; } }; }
        });
        $this->app->instance('encrypter', new \Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC'));
        $gate = $this->createMock(\Illuminate\Contracts\Auth\Access\Gate::class);
        $gate->method('forUser')->willReturnSelf();
        $gate->method('check')->willReturnCallback(function ($ability) use ($issuePermission) {
            return $ability === 'view-billing-invoices' || ($issuePermission && $ability === 'issue-billing-invoices');
        });
        $this->app->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gate);
        $branches = $this->createMock(\Modules\Cargo\Services\BranchAccessService::class);
        $branches->method('branchIdsFor')->willReturn(collect($branchAllowed ? [2] : [9]));
        $this->app->instance(\Modules\Cargo\Services\BranchAccessService::class, $branches);
        $this->app['config']->set('zra.capture_enabled', true);
        try {
            $id = $this->draft();
            try {
                $this->ledger->issue($id, 3);
                $this->assertTrue($issuePermission && $branchAllowed, 'Unauthorized capture succeeded');
                $this->assertSame(1, $this->db->table('zra_documents')->count());
                $this->assertSame('prepared', $this->db->table('zra_documents')->first()->state);
                $this->assertSame('issued', $this->db->table('billing_invoices')->find($id)->status);
                $this->assertSame(0, $this->db->table('billing_payments')->count());
            } catch (DomainException $error) {
                if ($issuePermission && $branchAllowed) throw $error;
                $this->assertSame(0, $this->db->table('zra_documents')->count());
                $this->assertSame('draft', $this->db->table('billing_invoices')->find($id)->status);
            }
        } finally {
            if ($previousResolver) \Illuminate\Database\Eloquent\Model::setConnectionResolver($previousResolver);
            else \Illuminate\Database\Eloquent\Model::unsetConnectionResolver();
        }
    }

    public static function captureAuthorizationCases(): array
    {
        return ['issuer without ZRA permission'=>[true, true], 'outside branch'=>[true, false], 'no issue permission'=>[false, true]];
    }

    /** @dataProvider fiscalVoidEnvironments */
    public function test_only_production_fiscal_records_block_void_when_environment_is_known(string $environment, string $state): void
    {
        $this->creditSchema();
        $id = $this->draft();
        $this->ledger->issue($id, 3);
        $this->db->table('zra_documents')->insert([
            'invoice_id'=>$id, 'kind'=>'invoice', 'state'=>$state, 'environment'=>$environment,
        ]);
        if ($environment === 'production') {
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('credit adjustment');
        }
        $this->ledger->void($id, 3, 'Wrong invoice');
        $this->assertSame('void', $this->db->table('billing_invoices')->find($id)->status);
        $this->assertSame(1, $this->db->table('zra_documents')->count());
    }

    public static function fiscalVoidEnvironments(): array
    {
        return [['sandbox', 'prepared'], ['sandbox', 'accepted'], ['production', 'prepared'], ['production', 'accepted']];
    }

}
