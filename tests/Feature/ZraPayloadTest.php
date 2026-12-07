<?php

namespace Tests\Feature;

use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Billing\Services\InvoiceLedger;
use Modules\Zra\Services\FiscalPreparation;
use Modules\Zra\Services\SubmissionWorkflow;
use Modules\Zra\Services\SalesPayloadBuilder;
use Tests\TestCase;

class ZraPayloadTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;
    private object $device;
    private object $document;
    private int $item;
    private array $options;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000001_create_zra_preparation_tables.php');
        require_once base_path('Modules/Zra/Database/Migrations/2026_11_12_000002_create_zra_submission_outbox.php');
        if (!Schema::hasTable('zra_devices')) (new \CreateZraPreparationTables)->up();
        if (!Schema::hasTable('zra_submissions')) (new \CreateZraSubmissionOutbox)->up();
        config(['zra.enabled' => false, 'zra.environment' => 'sandbox']);
        Http::fake();
        $this->actor = User::create(['name' => 'Payload Tester', 'email' => 'payload@example.test', 'role' => User::ADMIN, 'password' => bcrypt('test')]);
        $id = DB::table('zra_devices')->insertGetId(['branch_id' => 1, 'environment' => 'sandbox', 'tpin' => '1000000000', 'bhf_id' => '000',
            'serial_number' => 'PAYLOAD-TEST', 'sdc_id' => 'SDC0000000001', 'state' => 'initialized', 'created_at' => now(), 'updated_at' => now()]);
        $this->device = DB::table('zra_devices')->find($id);
        foreach (self::referenceResponses() as $dataset => $body) {
            DB::table('zra_reference_responses')->insert(['device_id' => $id, 'dataset' => $dataset,
                'requested_since' => '20231215000000', 'response_date' => $body['resultDt'], 'response' => json_encode($body), 'created_at' => now()]);
        }
        $this->invoice();
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    /** Reusable synthetic synchronized-response fixture; class IDs outside 04/10/17/33 are fixture-only. */
    public static function referenceResponses(): array
    {
        $taxes = [];
        $rates = ['A' => '16', 'B' => '16', 'C1' => '0', 'C2' => '0', 'C3' => '0', 'D' => '0', 'E' => '0',
            'RVAT' => '16', 'F' => '10', 'IPL1' => '5', 'IPL2' => '0', 'TL' => '1.5', 'ECM' => '5', 'EXEEG' => '3', 'TOT' => '0'];
        foreach ($rates as $code => $rate) $taxes[] = ['cd' => $code, 'userDfnNm1' => $rate];
        $groups = [['cdCls' => '04', 'cdClsNm' => 'Taxation Type', 'dtlList' => $taxes]];
        foreach ([['17', 'Packaging Unit', ['EA']], ['10', 'Unit of measures', ['U']], ['33', 'Currency', ['ZMW']],
            ['P1', 'Payment Method', ['01', '02', '08']], ['T1', 'Transaction Type', ['N']],
            ['R1', 'Sales Receipt Type', ['S', 'R']], ['S1', 'Transaction Progress', ['02', '05']],
            ['C1', 'Credit Note Reason', ['01', '07']]] as [$id, $name, $codes]) {
            $groups[] = ['cdCls' => $id, 'cdClsNm' => $name, 'dtlList' => array_map(static fn ($code) => ['cd' => $code], $codes)];
        }
        return [
            'codes' => ['resultCd' => '000', 'resultDt' => '20261112120000', 'data' => ['clsList' => $groups]],
            'classifications' => ['resultCd' => '000', 'resultDt' => '20261112120000', 'data' => ['itemClsList' => [
                ['itemClsCd' => '78101800', 'itemClsLvl' => 4, 'taxTyCd' => null, 'useYn' => 'Y'],
            ]]],
        ];
    }

    private function invoice(array $overrides = []): void
    {
        $invoice = app(InvoiceLedger::class)->createDraft([
            'request_key' => (string) Str::uuid(), 'client_id' => 1, 'branch_id' => 1, 'currency' => 'ZMW',
            'issue_date' => '2026-11-12', 'due_date' => '2026-11-30',
            'customer_snapshot' => ['name' => 'Snapshot Customer'], 'issuer_snapshot' => ['name' => 'NWC'],
            'items' => [array_merge(['description' => 'Freight', 'quantity' => '2', 'unit_price' => '100',
                'tax_percent' => '16', 'tax_category' => 'standard'], $overrides)],
        ], $this->actor->id);
        app(InvoiceLedger::class)->issue($invoice, $this->actor->id);
        $id = app(FiscalPreparation::class)->invoice($invoice, (string) Str::uuid(), $this->actor);
        $this->document = DB::table('zra_documents')->find($id);
        $this->item = (int) DB::table('billing_invoice_items')->where('invoice_id', $invoice)->value('id');
        $this->options = ['pmtTyCd' => '01', 'items' => [$this->item => ['itemCd' => 'FREIGHT', 'itemClsCd' => '78101800',
            'pkgUnitCd' => 'EA', 'qtyUnitCd' => 'U', 'vatCatCd' => 'A', 'registeredService' => true]]];
    }

    private function build(): array
    {
        return app(SalesPayloadBuilder::class)->build($this->document, $this->device, $this->options);
    }

    public function test_customer_tpin_from_invoice_details_is_sent_with_the_sale(): void
    {
        $snapshot=app(FiscalPreparation::class)->snapshot($this->document);
        $snapshot['invoice']['document_details']=json_encode(['customer_tpin'=>'1000000001']);
        $json=json_encode($snapshot,JSON_THROW_ON_ERROR);
        $this->document->snapshot=Crypt::encryptString($json);
        $this->document->fingerprint=hash('sha256',$json);
        $this->assertSame('1000000001',$this->build()['custTpin']);
    }

    private function freeze(object $document, array $payload, string $state): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        DB::table('zra_submissions')->insert(['document_id' => $document->id, 'device_id' => $this->device->id,
            'created_by' => $this->actor->id, 'environment' => 'sandbox', 'cis_invoice_number' => $payload['cisInvcNo'],
            'endpoint' => 'https://vsdc.example.test', 'payload' => Crypt::encryptString($json), 'payload_hash' => hash('sha256', $json),
            'options_hash' => hash('sha256', '{}'), 'state' => $state, 'queued_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function accept(): int
    {
        $this->freeze($this->document, $this->build(), 'accepted');
        DB::table('zra_documents')->where('id', $this->document->id)->update(['state' => 'accepted', 'sdc_id' => $this->device->sdc_id, 'receipt_number' => '42']);
        return (int) $this->document->id;
    }

    private function credit(int $original, int $amount = 11600): void
    {
        $id = app(FiscalPreparation::class)->credit($original, [$this->item => $amount], 'Service adjustment', (string) Str::uuid(), $this->actor);
        $this->document = DB::table('zra_documents')->find($id);
        $this->options['rfdRsnCd'] = '01';
        $this->options['items'][$this->item]['creditQty'] = '1.00';
    }

    public function test_real_builder_enqueue_freezes_payload_and_is_idempotent(): void
    {
        config(['zra.enabled' => true, 'zra.submissions_enabled' => true, 'zra.base_url' => 'https://vsdc.example.test']);
        $expected = $this->build();
        $workflow = app(SubmissionWorkflow::class);
        $id = $workflow->enqueue($this->document->id, $this->device->id, $this->options, $this->actor);
        $this->assertSame($id, $workflow->enqueue($this->document->id, $this->device->id, $this->options, $this->actor));
        $row = DB::table('zra_submissions')->find($id);
        $this->assertSame('queued', $row->state);
        $this->assertSame('queued', DB::table('zra_documents')->find($this->document->id)->state);
        $this->assertSame(1, DB::table('zra_submissions')->count());
        $this->assertStringNotContainsString('Snapshot Customer', $row->payload);
        $json = Crypt::decryptString($row->payload);
        $this->assertSame(hash('sha256', $json), $row->payload_hash);
        $this->assertEquals($expected, json_decode($json, true));
        $this->options['pmtTyCd'] = '08';
        try {
            $workflow->enqueue($this->document->id, $this->device->id, $this->options, $this->actor);
            $this->fail('Changed options were allowed to replace the frozen payload.');
        } catch (DomainException $error) {
            $this->assertStringContainsString('different details', $error->getMessage());
        }
        $this->assertSame($row->payload, DB::table('zra_submissions')->find($id)->payload);
        Http::assertNothingSent();
    }

    public function test_supplier_tpin_must_match_fiscal_device(): void
    {
        $snapshot = app(FiscalPreparation::class)->snapshot($this->document);
        $snapshot['invoice']['issuer_snapshot'] = json_encode(['name'=>'NWC', 'tpin'=>'1000000001']);
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $this->document->snapshot = Crypt::encryptString($json);
        $this->document->fingerprint = hash('sha256', $json);
        $this->expectExceptionMessage('supplier TPIN does not match');
        $this->build();
    }

    public function test_current_sandbox_reference_labels_and_split_levy_rates(): void
    {
        $response = self::referenceResponses()['codes'];
        $levyGroups = ['IPL1'=>'61', 'IPL2'=>'61', 'TL'=>'62', 'ECM'=>'60', 'EXEEG'=>'60'];
        $levies = [];
        $taxes = [];
        foreach ($response['data']['clsList'][0]['dtlList'] as $entry) {
            $code = $entry['cd'];
            $entry['userDfnCd1'] = $entry['userDfnNm1'];
            unset($entry['userDfnNm1']);
            if (isset($levyGroups[$code])) {
                $levies[$levyGroups[$code]][] = $entry;
            } elseif ($code !== 'F') {
                $taxes[] = $entry;
            }
        }
        $response['data']['clsList'][0]['dtlList'] = $taxes;
        foreach ($response['data']['clsList'] as &$group) {
            if ($group['cdClsNm'] === 'Transaction Progress') $group['cdClsNm'] = 'Sale Status';
        }
        unset($group);
        foreach ($levies as $id => $entries) {
            $response['data']['clsList'][] = ['cdCls'=>(string) $id, 'dtlList'=>$entries];
        }
        DB::table('zra_reference_responses')->where('dataset', 'codes')->update(['response'=>json_encode($response)]);

        $payload = $this->build();
        $this->assertEquals(16, $payload['taxRtA']);
        $this->assertEquals(5, $payload['taxRtIpl1']);
        $this->assertEquals(1.5, $payload['taxRtTl']);
        $this->assertEquals(3, $payload['taxRtExeeg']);
        $this->assertEquals(0, $payload['taxRtF']);
        $this->assertEquals(232, $payload['totAmt']);
    }

    public function test_non_vat_issuer_can_use_the_sandbox_turnover_mapping(): void
    {
        $this->invoice(['tax_percent'=>'0', 'tax_category'=>'non_vat']);
        $snapshot = app(FiscalPreparation::class)->snapshot($this->document);
        $snapshot['invoice']['issuer_snapshot'] = json_encode(['name'=>'Sandbox issuer', 'vat_status'=>'not_registered']);
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $this->document->snapshot = Crypt::encryptString($json);
        $this->document->fingerprint = hash('sha256', $json);
        $this->options['items'][$this->item]['vatCatCd'] = 'TOT';
        $this->options['items'][$this->item]['itemClsCd'] = '8010160400';
        $reference = self::referenceResponses()['classifications'];
        $reference['data']['itemClsList'][] = ['itemClsCd'=>'8010160400', 'itemClsLvl'=>5, 'taxTyCd'=>'A', 'useYn'=>'Y'];
        DB::table('zra_reference_responses')->where('dataset', 'classifications')
            ->update(['response'=>json_encode($reference), 'requested_since'=>'20160523000000']);

        $payload = $this->build();
        $this->assertEquals(0, $payload['taxblAmtTot']);
        $this->assertEquals(200, $payload['totTaxblAmt']);
        $this->assertEquals(200, $payload['totAmt']);
        $this->assertEquals(0, $payload['taxAmtTot']);
        $this->assertEquals(0, $payload['totTaxAmt']);
        $this->assertArrayHasKey('vatCatCd', $payload['itemList'][0]);
        $this->assertNull($payload['itemList'][0]['vatCatCd']);
    }

    public function test_installments_do_not_change_the_frozen_sale_or_create_another_submission(): void
    {
        config(['zra.enabled'=>true, 'zra.submissions_enabled'=>true, 'zra.base_url'=>'https://vsdc.example.test']);
        $workflow = app(SubmissionWorkflow::class);
        $ledger = app(InvoiceLedger::class);
        $invoice = $this->document->invoice_id;
        $id = $workflow->enqueue($this->document->id, $this->device->id, $this->options, $this->actor);
        $frozen = DB::table('zra_submissions')->find($id)->payload;
        $first = ['request_key'=>(string) Str::uuid(), 'currency'=>'ZMW', 'amount'=>'100', 'paid_on'=>'2026-11-12', 'method'=>'cash'];
        $payment = $ledger->recordPayment($invoice, $first, $this->actor->id);
        $this->assertSame('partially_paid', $ledger->summary($invoice, '2026-11-12')['status']);
        $this->assertSame($payment->id, $ledger->recordPayment($invoice, $first, $this->actor->id)->id);
        $ledger->recordPayment($invoice, array_replace($first, [
            'request_key'=>(string) Str::uuid(), 'amount'=>'132', 'method'=>'bank_transfer', 'reference'=>'TEST-EFT',
        ]), $this->actor->id);
        $this->assertSame('paid', $ledger->summary($invoice, '2026-11-12')['status']);
        $this->assertSame($id, $workflow->enqueue($this->document->id, $this->device->id, $this->options, $this->actor));
        $this->assertSame($frozen, DB::table('zra_submissions')->find($id)->payload);
        $this->assertSame(1, DB::table('zra_submissions')->count());
        $this->assertSame(2, DB::table('billing_payments')->count());
    }

    public function test_normal_invoice_is_detached_uses_snapshots_and_has_no_side_effects(): void
    {
        $payload = $this->build();
        $snapshot = app(FiscalPreparation::class)->snapshot($this->document);
        $this->assertSame($snapshot['invoice']['number'], $payload['cisInvcNo']);
        $this->assertEquals(232, $payload['totAmt']);
        $this->assertEquals(200, $payload['totTaxblAmt']);
        $this->assertEquals(32, $payload['totTaxAmt']);
        $this->assertEquals(116, $payload['itemList'][0]['prc']);
        $this->assertSame('Payload Tester', $payload['regrNm']);
        $this->assertSame('01', $payload['pmtTyCd']);
        DB::table('billing_invoice_items')->where('id', $this->item)->update(['description' => 'Changed live item']);
        $this->assertSame($payload, $this->build());
        $this->assertSame('Freight', json_decode(json_encode($payload), true)['itemList'][0]['itemNm']);
        $this->assertSame(0, DB::table('zra_submissions')->count());
        $this->assertSame('prepared', DB::table('zra_documents')->find($this->document->id)->state);
    }

    /** @dataProvider discounts */
    public function test_tax_inclusive_discount_accounting(string $mode, string $price, string $discount): void
    {
        $this->invoice(['tax_mode' => $mode, 'unit_price' => $price, 'discount' => $discount]);
        $payload = $this->build();
        $line = $payload['itemList'][0];
        $this->assertEquals(232, $line['splyAmt']);
        $this->assertEquals(23.2, $line['dcAmt']);
        $this->assertEquals(10, $line['dcRt']);
        $this->assertEquals(208.8, $payload['totAmt']);
        $this->assertEquals(28.8, $payload['totTaxAmt']);
        $this->assertEquals(0, $payload['cashDcAmt']);
    }

    public static function discounts(): array { return [['exclusive', '100', '20'], ['inclusive', '116', '23.20']]; }

    /** @dataProvider invalidOptions */
    public function test_invalid_options_fail_closed(string $field, $value, string $message): void
    {
        if ($field === 'pmtTyCd') $this->options[$field] = $value;
        else $this->options['items'][$this->item][$field] = $value;
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);
        $this->build();
    }

    public static function invalidOptions(): array
    {
        return [['pmtTyCd', '1', 'code'], ['pmtTyCd', '', 'pmtTyCd'], ['itemCd', '', 'itemCd'],
            ['registeredService', false, 'Acknowledge'], ['vatCatCd', 'B', 'Unsupported'], ['vatCatCd', 'F', 'Unsupported'],
            ['vatCatCd', 'C1', 'Export'], ['vatCatCd', 'C2', 'lpoNumber'], ['itemClsCd', 'unknown', 'classification'],
            ['qtyUnitCd', 'missing', 'qtyUnitCd']];
    }

    public function test_usd_is_blocked_even_with_an_exchange_rate(): void
    {
        $this->document->currency = 'USD'; $this->options['exchangeRt'] = '25';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('Only ZMW'); $this->build();
    }

    public function test_acknowledgement_cannot_enable_production(): void
    {
        $this->device->environment = 'production';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('sandbox-only'); $this->build();
    }

    /** @dataProvider semantics */
    public function test_semantic_categories(string $billing, string $vat): void
    {
        $this->invoice(['tax_percent' => '0', 'tax_category' => $billing]);
        $this->options['items'][$this->item]['vatCatCd'] = $vat;
        if ($vat === 'C2') $this->options['lpoNumber'] = 'LPO-001';
        $this->assertEquals(0, $this->build()['totTaxAmt']);
    }

    public static function semantics(): array { return [['zero_rated', 'C2'], ['zero_rated', 'C3'], ['exempt', 'D']]; }

    public function test_non_vat_semantics_are_not_guessed(): void
    {
        $this->invoice(['tax_percent' => '0', 'tax_category' => 'non_vat']);
        $this->options['items'][$this->item]['vatCatCd'] = 'E';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('Snapshot tax'); $this->build();
    }

    /** @dataProvider referenceFailures */
    public function test_reference_failures(string $failure): void
    {
        $dataset = $failure === 'inactive-classification' ? 'classifications' : 'codes';
        $body = self::referenceResponses()[$dataset];
        if ($failure === 'inactive-classification') $body['data']['itemClsList'][0]['useYn'] = 'N';
        if ($failure === 'missing-rate') unset($body['data']['clsList'][0]['dtlList'][0]['userDfnNm1']);
        if ($failure === 'inactive-code') $body['data']['clsList'][0]['dtlList'][0]['useYn'] = 'N';
        if ($failure === 'missing-codes') $body['data']['clsList'] = [];
        DB::table('zra_reference_responses')->where('dataset', $dataset)->update(['response' => json_encode($body)]);
        $this->expectException(DomainException::class); $this->build();
    }

    public static function referenceFailures(): array { return [['inactive-classification'], ['missing-rate'], ['inactive-code'], ['missing-codes']]; }

    public function test_multiple_credits_use_original_receipt_mapping_and_frozen_quantities(): void
    {
        $original = $this->accept();
        $this->credit($original);
        $first = $this->build();
        $this->assertSame(42, $first['orgInvcNo']);
        $this->assertSame($this->device->sdc_id, $first['orgSdcId']);
        $this->assertSame('NWC-CN-'.$this->document->id, $first['cisInvcNo']);
        $this->assertEquals(1, $first['itemList'][0]['qty']);
        $this->freeze($this->document, $first, 'queued');
        $this->credit($original);
        $second = $this->build();
        $this->assertEquals(232, $first['totAmt'] + $second['totAmt']);
        $this->assertEquals(32, $first['totTaxAmt'] + $second['totTaxAmt']);
    }

    public function test_credit_requires_explicit_quantity(): void
    {
        $this->credit($this->accept());
        unset($this->options['items'][$this->item]['creditQty']);
        $this->expectException(DomainException::class); $this->build();
    }

    public function test_credit_cannot_change_original_mapping(): void
    {
        $this->credit($this->accept());
        $this->options['items'][$this->item]['itemCd'] = 'OTHER';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('mapping differs'); $this->build();
    }

    public function test_credit_cannot_guess_quantity_from_amount(): void
    {
        $this->credit($this->accept(), 3333);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('reconcile exactly'); $this->build();
    }

    public function test_unfrozen_prior_credit_blocks_new_quantity_reservation(): void
    {
        $original = $this->accept(); $this->credit($original); $this->credit($original);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('frozen submission'); $this->build();
    }

    public function test_cancelled_prior_credit_does_not_reserve_quantity(): void
    {
        $original = $this->accept(); $this->credit($original);
        DB::table('zra_documents')->where('id', $this->document->id)->update(['state' => 'cancelled']);
        $this->credit($original);
        $this->assertEquals(116, $this->build()['totAmt']);
    }

    public function test_cumulative_frozen_quantities_cannot_exceed_original(): void
    {
        $original = $this->accept(); $this->credit($original);
        $prior = $this->build();
        $prior['itemList'][0]['qty'] = 2;
        $this->freeze($this->document, $prior, 'queued');
        $this->credit($original);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('remaining original quantity'); $this->build();
    }

    public function test_original_payload_hash_is_checked(): void
    {
        $original = $this->accept(); $this->credit($original);
        DB::table('zra_submissions')->where('document_id', $original)->update(['payload_hash' => str_repeat('0', 64)]);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('fingerprint'); $this->build();
    }

    public function test_credit_quantity_over_original_is_rejected(): void
    {
        $this->credit($this->accept());
        $this->options['items'][$this->item]['creditQty'] = '3';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('remaining original quantity'); $this->build();
    }

    public function test_billing_category_cannot_be_reclassified_by_mapping(): void
    {
        $this->invoice(['tax_percent' => '0', 'tax_category' => 'exempt']);
        $this->options['items'][$this->item]['vatCatCd'] = 'C3';
        $this->expectException(DomainException::class); $this->expectExceptionMessage('Snapshot tax'); $this->build();
    }

    public function test_catalog_does_not_fall_back_to_old_active_classifications(): void
    {
        $body = self::referenceResponses()['classifications'];
        $body['data']['itemClsList'][0]['useYn'] = 'N';
        DB::table('zra_reference_responses')->insert(['device_id' => $this->device->id, 'dataset' => 'classifications',
            'requested_since' => '20231215000000', 'response_date' => $body['resultDt'], 'response' => json_encode($body), 'created_at' => now()]);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('classification'); $this->build();
    }

    public function test_snapshot_tampering_fails(): void
    {
        $this->document->fingerprint = str_repeat('0', 64);
        $this->expectException(DomainException::class); $this->expectExceptionMessage('fingerprint'); $this->build();
    }
}
