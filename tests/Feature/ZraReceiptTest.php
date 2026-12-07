<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt,DB,Http};
use Illuminate\Support\Str;
use Modules\Billing\Services\{DocumentPdf,InvoiceLedger};
use Modules\Zra\Services\{FiscalPreparation,FiscalPresentation};
use Tests\TestCase;

class ZraReceiptTest extends TestCase
{
    use RefreshDatabase;
    private $actor;
    private int $invoice;
    private int $fiscalId;
    private $payment;

    protected function setUp(): void
    {
        parent::setUp();
        config(['zra.environment'=>'sandbox','zra.capture_enabled'=>false,'zra.enabled'=>false,'zra.submissions_enabled'=>false]);
        Http::fake();
        $this->actor=User::create(['name'=>'Receipt tester','email'=>'receipt@example.test','password'=>bcrypt('test'),'role'=>User::ADMIN]);
        $ledger=app(InvoiceLedger::class);
        $this->invoice=$ledger->createDraft(['request_key'=>(string)Str::uuid(),'client_id'=>1,'branch_id'=>1,'currency'=>'ZMW',
            'issue_date'=>'2026-11-12','due_date'=>'2026-11-30','customer_snapshot'=>['name'=>'Test Customer','tpin'=>'1000000001','address'=>'Customer Road'],
            'issuer_snapshot'=>['name'=>'New World Cargo Test','address'=>'Lusaka Test Road','tpin'=>'1000000000'],
            'items'=>[['description'=>'Freight service','quantity'=>'2','unit_price'=>'50','tax_percent'=>'16']]],$this->actor->id);
        $ledger->issue($this->invoice,$this->actor->id);
        $this->fiscalId=app(FiscalPreparation::class)->invoice($this->invoice,(string)Str::uuid(),$this->actor);
        $this->payment=$ledger->recordPayment($this->invoice,['request_key'=>(string)Str::uuid(),'amount'=>'40','currency'=>'ZMW','method'=>'cash','paid_on'=>'2026-11-12'],$this->actor->id);
    }

    protected function tearDown(): void { Http::assertNothingSent(); parent::tearDown(); }

    private function accepted(array $changes=[]): void
    {
        // Synthetic acceptance fixture only. No VSDC request is made.
        $data=array_merge(['rcptNo'=>123,'sdcId'=>'TEST-SDC','rcptSign'=>'TEST-SIGNATURE','intrlData'=>'TEST-INTERNAL',
            'vsdcRcptPbctDate'=>'20261112120000','mrcNo'=>'TEST-MACHINE','qrCodeUrl'=>'https://sandboxportal.zra.org.zm/verify/test-receipt'],$changes);
        DB::table('zra_documents')->where('id',$this->fiscalId)->update(['state'=>'accepted','sdc_id'=>'TEST-SDC','receipt_number'=>'123',
            'fiscal_response'=>Crypt::encryptString(json_encode(['resultCd'=>'000','data'=>$data]))]);
    }

    private function document(): object { return DB::table('billing_invoices')->find($this->invoice); }
    private function html(): string
    {
        $document=$this->document();
        $fiscal=app(FiscalPresentation::class)->forInvoice($this->invoice);
        return view('billing::receipt',['document'=>$document,'receipt'=>$this->payment,'fiscal'=>$fiscal,
            'items'=>DB::table('billing_invoice_items')->where('invoice_id',$this->invoice)->get(),
            'billingSummary'=>app(InvoiceLedger::class)->summary($this->invoice,date('Y-m-d'))])->render();
    }

    public function test_unsigned_receipt_is_an_acknowledgement_with_no_invented_signature(): void
    {
        $html=$this->html();
        $this->assertStringContainsString('not a tax invoice',$html);
        $this->assertStringContainsString('ZMW 40.00',$html);
        $this->assertStringContainsString('ZMW 76.00',$html);
        $this->assertStringNotContainsString('Fiscal signature:',$html);
        $this->assertStringStartsWith('%PDF-',app(DocumentPdf::class)->receipt($this->document(),$this->payment));
    }

    public function test_accepted_original_is_referenced_by_each_instalment_without_new_submission(): void
    {
        $this->accepted();
        $fiscal=app(FiscalPresentation::class)->forInvoice($this->invoice);
        $this->assertSame('accepted',$fiscal['state']);
        $this->assertSame('123',$fiscal['receipt_number']);
        $this->assertTrue($fiscal['tax_invoice_ready']);
        $png=base64_decode(substr($fiscal['qr_image'],strlen('data:image/png;base64,')));
        $this->assertSame("\x89PNG\r\n\x1a\n",substr($png,0,8));
        $html=$this->html();
        foreach(['Sandbox - not a tax invoice','TEST-SIGNATURE','TEST-INTERNAL','TEST-MACHINE','1000000000','Customer Road','Original invoice services','ZMW 116.00','ZMW 40.00','ZMW 76.00','data:image/png;base64,'] as $text) $this->assertStringContainsString($text,$html);
        $first=app(DocumentPdf::class)->receipt($this->document(),$this->payment);
        $this->payment=app(InvoiceLedger::class)->recordPayment($this->invoice,['request_key'=>(string)Str::uuid(),'amount'=>'76','currency'=>'ZMW','method'=>'cash','paid_on'=>'2026-11-12'],$this->actor->id);
        $second=app(DocumentPdf::class)->receipt($this->document(),$this->payment);
        $this->assertStringStartsWith('%PDF-',$first);
        $this->assertStringStartsWith('%PDF-',$second);
        $this->assertStringContainsString('TEST-SIGNATURE',$this->html());
        $this->assertSame(1,DB::table('zra_documents')->count());
        $this->assertSame(0,DB::table('zra_submissions')->count());
        if (getenv('NWC_RECEIPT_ARTIFACTS') === '1') {
            file_put_contents('/tmp/nwc-sandbox-receipt-test.pdf',$first);
            file_put_contents('/tmp/nwc-sandbox-receipt-qr.png',$png);
        }
    }

    public function test_acceptance_bypasses_unsigned_cache_without_deleting_original(): void
    {
        $pdf=app(DocumentPdf::class);
        $original=$pdf->get('invoices',$this->invoice);
        $this->accepted();
        $signed=$pdf->get('invoices',$this->invoice);
        $this->assertNotSame($original,$signed);
        $this->assertSame($original,base64_decode(DB::table('billing_documents')->value('pdf_base64')));
        $this->assertSame(1,DB::table('billing_documents')->count());
    }

    /** @dataProvider invalidMetadata */
    public function test_invalid_fiscal_metadata_never_prints_signature(array $changes): void
    {
        $this->accepted($changes);
        $this->assertSame('unverified',app(FiscalPresentation::class)->forInvoice($this->invoice)['state']);
        $this->assertStringNotContainsString('TEST-SIGNATURE',$this->html());
        $this->assertStringContainsString('not a tax invoice',$this->html());
    }
    public static function invalidMetadata(): array
    {
        return [[['sdcId'=>'OTHER']],[['rcptNo'=>999]],[['mrcNo'=>'']],[['intrlData'=>'']],
            [['qrCodeUrl'=>'https://zra.org.zm.evil.test/verify']],[['qrCodeUrl'=>'javascript:alert(1)']]];
    }

    public function test_corrupt_evidence_does_not_prevent_payment_receipt_download(): void
    {
        $this->accepted();
        DB::table('zra_documents')->where('id',$this->fiscalId)->update(['fiscal_response'=>'corrupt']);
        $this->assertSame('unverified',app(FiscalPresentation::class)->forInvoice($this->invoice)['state']);
        $this->assertStringStartsWith('%PDF-',app(DocumentPdf::class)->receipt($this->document(),$this->payment));
    }

    public function test_receipt_cannot_be_attached_to_another_invoice(): void
    {
        $this->payment->invoice_id=999;
        $this->expectException(\DomainException::class);
        app(DocumentPdf::class)->receipt($this->document(),$this->payment);
    }

    public function test_production_reference_is_only_used_for_original_tax_invoice_not_payment_acknowledgement(): void
    {
        config(['zra.environment'=>'production']);
        DB::table('zra_documents')->where('id',$this->fiscalId)->update(['environment'=>'production']);
        $this->accepted(['qrCodeUrl'=>'https://portal.zra.org.zm/verify/test-receipt']);
        $html=view('billing::document',['type'=>'invoices','document'=>$this->document(),
            'items'=>DB::table('billing_invoice_items')->where('invoice_id',$this->invoice)->get()])->render();
        $this->assertStringContainsString('TAX INVOICE',$html);
        $this->assertStringContainsString('TEST-SDC/123',$html);
        $this->assertStringNotContainsString('TAX INVOICE',$this->html());
        $this->assertStringContainsString('not a separate tax invoice',$this->html());
        $this->accepted(); // Sandbox verification link must not label a production document as signed.
        $this->assertSame('unverified',app(FiscalPresentation::class)->forInvoice($this->invoice)['state']);
    }

    public function test_missing_acceptance_body_prints_unsigned_acknowledgement(): void
    {
        DB::table('zra_documents')->where('id',$this->fiscalId)->update(['state'=>'accepted','fiscal_response'=>null]);
        $this->assertSame('unverified',app(FiscalPresentation::class)->forInvoice($this->invoice)['state']);
        $this->assertStringStartsWith('%PDF-',app(DocumentPdf::class)->receipt($this->document(),$this->payment));
    }
}
