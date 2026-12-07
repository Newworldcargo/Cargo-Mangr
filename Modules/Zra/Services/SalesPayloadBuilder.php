<?php

namespace Modules\Zra\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Modules\Billing\Services\InvoiceAmounts;

/**
 * Pure preparation: returns a detached JSON-ready value; does not persist or submit it.
 * The caller must persist the returned payload before submission/retry.
 *
 * Options: pmtTyCd, optional lpoNumber, credit-only rfdRsnCd,
 * items[billing_item_id] = {itemCd,itemClsCd,pkgUnitCd,qtyUnitCd,vatCatCd,
 * registeredService:true, creditQty?:decimal-string}.
 * registeredService acknowledges this exact mapping was registered via /items/saveItem
 * as itemTyCd=3, without other levies. It is not proof of remote registration.
 * Credit reservations use encrypted outbox payloads. Enqueue must serialize
 * builds under the billing invoice lock (SubmissionWorkflow does this).
 */
final class SalesPayloadBuilder
{
    public function build(object $document, object $device, array $options): array
    {
        if (($device->environment ?? null) !== 'sandbox') throw new DomainException('Service registration acknowledgement is sandbox-only.');
        if (($device->state ?? null) !== 'initialized' || empty($device->sdc_id)
            || ($device->environment ?? null) !== config('zra.environment')
            || (int) ($document->branch_id ?? 0) !== (int) ($device->branch_id ?? -1)
            || !preg_match('/^[0-9]{10}$/D', $device->tpin ?? '') || !preg_match('/^[0-9]{3}$/D', $device->bhf_id ?? '')) {
            throw new DomainException('Select an initialized device for the document branch and environment.');
        }
        if (($document->currency ?? null) !== 'ZMW') throw new DomainException('Only ZMW is supported; foreign currency needs a confirmed FX policy.');
        if (!in_array($document->kind ?? null, ['invoice', 'credit_note'], true)) throw new DomainException('Unsupported fiscal document kind.');
        $preparation = app(FiscalPreparation::class);
        $snapshot = $preparation->snapshot($document);
        $credit = $document->kind === 'credit_note';
        $originalItems = [];
        $original = null; $acceptedItems = []; $used = [];
        if ($credit) {
            $original = DB::table('zra_documents')->find($document->original_id);
            if (!$original || $original->kind !== 'invoice' || $original->state !== 'accepted'
                || $original->currency !== 'ZMW' || (int) $original->branch_id !== (int) $document->branch_id
                || (int) $original->invoice_id !== (int) $document->invoice_id
                || ($snapshot['original_document_id'] ?? null) !== (int) $original->id
                || ($snapshot['original_sdc_id'] ?? null) !== $original->sdc_id
                || (string) ($snapshot['original_receipt_number'] ?? '') !== (string) $original->receipt_number
                || $original->sdc_id !== $device->sdc_id
                || !preg_match('/^[1-9][0-9]{0,14}$/D', (string) $original->receipt_number)) {
                throw new DomainException('Credit requires the accepted original receipt on this device.');
            }
            $originalSnapshot = $preparation->snapshot($original);
            $invoice = $originalSnapshot['invoice'] ?? [];
            $acceptedPayload = $this->submissionPayload((int) $original->id, (int) $device->id, true);
            foreach ($originalSnapshot['items'] ?? [] as $position => $line) {
                $originalItems[$line['id']] = $line;
                $acceptedItems[$line['id']] = $acceptedPayload['itemList'][$position] ?? [];
            }
            foreach (DB::table('zra_documents')->where('original_id', $original->id)->where('kind', 'credit_note')
                ->where('id', '<>', $document->id)->where('state', '<>', 'cancelled')->get() as $prior) {
                $priorSnapshot = $preparation->snapshot($prior);
                $priorPayload = null;
                foreach ($priorSnapshot['items'] as $position => $priorLine) {
                    $id = $priorLine['original_item_id'];
                    if (!array_key_exists($id, $snapshot['requested_amounts'] ?? [])) continue;
                    if ($priorPayload === null) $priorPayload = $this->submissionPayload((int) $prior->id, (int) $device->id);
                    $priorItem = $priorPayload['itemList'][$position] ?? [];
                    $this->sameMapping($priorItem, $acceptedItems[$id] ?? []);
                    $used[$id]['qty'] = ($used[$id]['qty'] ?? 0) + $this->payloadQuantity($priorItem);
                    $used[$id]['gross'] = ($used[$id]['gross'] ?? 0) + $this->minor($priorLine['total_minor']);
                    $used[$id]['tax'] = ($used[$id]['tax'] ?? 0) + $this->minor($priorLine['tax_minor']);
                }
            }
        } else {
            $invoice = $snapshot['invoice'] ?? [];
        }
        if (($invoice['currency'] ?? null) !== 'ZMW' || (int) ($invoice['id'] ?? 0) !== (int) $document->invoice_id
            || (int) ($invoice['branch_id'] ?? 0) !== (int) $document->branch_id || empty($invoice['issued_at'])) {
            throw new DomainException('The issued invoice snapshot does not match the document.');
        }
        $issuer = json_decode($invoice['issuer_snapshot'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $issuerTpin = $issuer['tpin'] ?? '';
        if ($issuerTpin !== '' && $issuerTpin !== $device->tpin) {
            throw new DomainException('The invoice supplier TPIN does not match the selected fiscal device.');
        }
        $nonVatIssuer = ($issuer['vat_status'] ?? null) === 'not_registered';
        $catalog = new ReferenceCatalog((int) $device->id);
        $rates = $catalog->taxRates();
        $payment = $this->text($options['pmtTyCd'] ?? null, 5, 'pmtTyCd');
        $catalog->namedCode(['Payment Method', 'Payment Type'], $payment);
        $catalog->code('33', 'ZMW');
        $catalog->namedCode(['Transaction Type'], 'N');
        $catalog->namedCode(['Sales Receipt Type', 'Sale Receipt Type'], $credit ? 'R' : 'S');
        $catalog->namedCode(['Sale Status', 'Transaction Progress'], $credit ? '05' : '02');
        $actor = DB::table('users')->find($document->created_by);
        if (!$actor) throw new DomainException('The document creator is unavailable.');
        $actorName = $this->text($actor->name, 60, 'creator name');
        $actorId = $this->text((string) $document->created_by, 20, 'creator id');
        $date = $this->date($credit ? (string) $document->created_at : $invoice['issued_at']);
        $customer = $invoice['customer_snapshot'] ?? [];
        if (is_string($customer)) $customer = json_decode($customer, true, 512, JSON_THROW_ON_ERROR);
        $details = $invoice['document_details'] ?? [];
        if (is_string($details)) $details = json_decode($details, true, 512, JSON_THROW_ON_ERROR);
        if (!empty($customer['tpin']) && !empty($details['customer_tpin']) && $customer['tpin'] !== $details['customer_tpin']) {
            throw new DomainException('The customer TPIN differs between the invoice and customer snapshot.');
        }
        $tpin = ($customer['tpin'] ?? '') ?: (($details['customer_tpin'] ?? '') ?: null);
        if ($tpin !== null && !preg_match('/^[0-9]{10}$/D', $tpin)) throw new DomainException('Invalid customer TPIN.');
        $payload = [
            'tpin' => $device->tpin, 'bhfId' => $device->bhf_id,
            'orgInvcNo' => $credit ? (int) $original->receipt_number : 0,
            'cisInvcNo' => $this->text($credit ? 'NWC-CN-'.$document->id : ($invoice['number'] ?? null), 50, 'cisInvcNo'),
            'custTpin' => $tpin, 'custNm' => isset($customer['name']) ? $this->text($customer['name'], 60, 'customer name') : null,
            'salesTyCd' => 'N', 'rcptTyCd' => $credit ? 'R' : 'S', 'pmtTyCd' => $payment,
            'salesSttsCd' => $credit ? '05' : '02', 'cfmDt' => $date, 'salesDt' => substr($date, 0, 8),
            'stockRlsDt' => null, 'cnclReqDt' => null, 'cnclDt' => null, 'rfdDt' => $credit ? $date : null,
            'rfdRsnCd' => null, 'prchrAcptcYn' => 'N', 'regrId' => $actorId, 'regrNm' => $actorName,
            'modrId' => $actorId, 'modrNm' => $actorName, 'saleCtyCd' => '1',
            'lpoNumber' => isset($options['lpoNumber']) ? $this->text($options['lpoNumber'], 50, 'lpoNumber') : null,
            'currencyTyCd' => 'ZMW', 'exchangeRt' => 1, 'destnCountryCd' => null,
            'dbtRsnCd' => null, 'invcAdjustReason' => $credit ? $this->text($snapshot['reason'] ?? null, 400, 'credit reason') : null,
            'cashDcRt' => 0, 'cashDcAmt' => 0,
        ];
        if ($credit) {
            $payload['orgSdcId'] = $original->sdc_id;
            $payload['rfdRsnCd'] = $this->text($options['rfdRsnCd'] ?? null, 5, 'rfdRsnCd');
            $catalog->namedCode(['Credit Note Reason', 'Credit Note Reason Code', 'Refund Reason'], $payload['rfdRsnCd']);
        }
        $buckets = [];
        foreach (ReferenceCatalog::TAX_FIELDS as $category => $field) {
            $payload['taxRt'.$field] = $rates[$category] / 100;
            $buckets[$category] = ['net' => 0, 'tax' => 0];
        }
        $lines = $snapshot['items'] ?? [];
        if (!$lines || count($lines) > 100 || !is_array($options['items'] ?? null)) throw new DomainException('Explicit mappings are required for every original billing item.');
        $seen = []; $total = 0; $taxTotal = 0; $payload['itemList'] = [];
        foreach ($lines as $line) {
            $id = $credit ? ($line['original_item_id'] ?? null) : ($line['id'] ?? null);
            if (!$id || isset($seen[$id]) || !is_array($options['items'][$id] ?? null)) throw new DomainException('Missing or duplicate original billing item mapping.');
            $seen[$id] = true;
            $mapping = $options['items'][$id];
            if (($mapping['registeredService'] ?? null) !== true) throw new DomainException('Acknowledge the exact mapping is an already registered service without other levies.');
            $mapped = [];
            foreach (['itemCd' => 100, 'itemClsCd' => 10, 'pkgUnitCd' => 5, 'qtyUnitCd' => 5, 'vatCatCd' => 5] as $key => $limit) {
                $mapped[$key] = $this->text($mapping[$key] ?? null, $limit, $key);
            }
            $category = $mapped['vatCatCd'];
            if (!in_array($category, ['A', 'C1', 'C2', 'C3', 'D', 'E', 'TOT'], true)) throw new DomainException('Unsupported service tax category (including B/MTV).');
            if (($category === 'TOT') !== $nonVatIssuer
                || ($category === 'TOT' && (($line['tax_category'] ?? null) !== 'non_vat' || $rates[$category] !== 0))) {
                throw new DomainException('Use the non-VAT turnover mapping only for explicitly non-VAT issuers and lines.');
            }
            // Export services require destination/customer evidence not held in the current snapshot.
            if ($category === 'C1') throw new DomainException('Export services require a confirmed destination/customer policy.');
            if ($category === 'C2' && !$payload['lpoNumber']) throw new DomainException('C2 requires lpoNumber.');
            $catalog->classification($mapped['itemClsCd'], $category);
            if ($category === 'TOT') $mapped['vatCatCd'] = null;
            $catalog->code('17', $mapped['pkgUnitCd']);
            $catalog->code('10', $mapped['qtyUnitCd']);
            $gross = $this->minor($line['total_minor'] ?? null);
            $tax = $this->minor($line['tax_minor'] ?? null);
            $rate = $this->minor($line['tax_basis_points'] ?? null);
            if ($gross <= 0 || $tax > $gross || $rate !== $rates[$category]
                || !$this->categoryMatches($line['tax_category'] ?? null, $category)
                || $gross - intdiv($gross * 10000 + intdiv(10000 + $rate, 2), 10000 + $rate) !== $tax) {
                throw new DomainException('Snapshot tax does not reconcile with the synchronized category rate.');
            }
            $source = $line;
            if ($credit) {
                $source = $originalItems[$id] ?? null;
                if (!$source || $this->minor($source['discount_minor'] ?? null) !== 0
                    || $gross > $this->minor($source['total_minor']) || $tax > $this->minor($source['tax_minor'])
                    || $rate !== $this->minor($source['tax_basis_points'])) {
                    throw new DomainException('Credit exceeds the original or requires unsupported discount reconciliation.');
                }
                $quantity = InvoiceAmounts::quantity($mapping['creditQty'] ?? '');
                $acceptedItem = $acceptedItems[$id] ?? [];
                $this->sameMapping($mapped, $acceptedItem);
                $originalQuantity = $this->payloadQuantity($acceptedItem);
                if ($this->payloadMinor($acceptedItem, 'totAmt') !== $this->minor($source['total_minor'])
                    || $this->payloadMinor($acceptedItem, 'vatAmt') !== $this->minor($source['tax_minor'])
                    || $this->payloadMinor($acceptedItem, 'dcAmt') !== 0
                    || $originalQuantity !== $this->quantity($source)
                    || $quantity + ($used[$id]['qty'] ?? 0) > $originalQuantity
                    || $gross + ($used[$id]['gross'] ?? 0) > $this->minor($source['total_minor'])
                    || $tax + ($used[$id]['tax'] ?? 0) > $this->minor($source['tax_minor'])) {
                    throw new DomainException('Credit exceeds remaining original quantity, value or tax.');
                }
                if ($quantity <= 0 || $quantity > $originalQuantity
                    || $gross * $originalQuantity !== $this->minor($source['total_minor']) * $quantity
                    || $tax * $originalQuantity !== $this->minor($source['tax_minor']) * $quantity) {
                    throw new DomainException('Explicit creditQty must reconcile exactly with original quantity, amount and tax.');
                }
            } else {
                $quantity = $this->quantity($line);
                if ($this->minor($line['subtotal_minor'] ?? null) - $this->minor($line['discount_minor'] ?? null) + $tax !== $gross) {
                    throw new DomainException('Snapshot line totals do not reconcile.');
                }
            }
            if ($quantity % 10 !== 0) throw new DomainException('VSDC sale quantities support at most two decimals.');
            $price = $this->minor($source['unit_price_minor'] ?? null);
            // Price in 1/10000 currency units; convert exclusive billing price to inclusive.
            $mode = $source['tax_mode'] ?? null;
            if (!in_array($mode, ['inclusive', 'exclusive'], true)) throw new DomainException('A known snapshot pricing mode is required.');
            $price4 = $mode === 'inclusive' ? $price * 100 : intdiv($price * (10000 + $rate) + 50, 100);
            if ($credit && (!isset($acceptedItem['prc']) || !is_numeric($acceptedItem['prc'])
                || abs((float) $acceptedItem['prc'] * 10000 - $price4) > 0.00001)) {
                throw new DomainException('Credit price differs from the accepted original payload.');
            }
            if ($price4 > intdiv(PHP_INT_MAX - 50000, $quantity)) throw new DomainException('Price/quantity multiplication exceeds safe bounds.');
            $supply = intdiv($price4 * $quantity + 50000, 100000);
            $discount = $supply - $gross;
            $expectedDiscount = $credit ? 0 : ($mode === 'inclusive'
                ? $this->minor($source['input_discount_minor'] ?? null)
                : intdiv($this->minor($source['discount_minor']) * (10000 + $rate) + 5000, 10000));
            if ($supply <= 0 || $discount < 0 || $discount !== $expectedDiscount) throw new DomainException('Tax-inclusive price and discount cannot reproduce the snapshot total.');
            $discountRate = intdiv($discount * 10000 + intdiv($supply, 2), $supply);
            if (intdiv($supply * $discountRate + 5000, 10000) !== $discount) throw new DomainException('Discount cannot be expressed at VSDC rate precision.');
            $payload['itemList'][] = $mapped + [
                'itemSeq' => count($payload['itemList']) + 1, 'itemNm' => $this->text($line['description'] ?? null, 200, 'item description'),
                'bcd' => null, 'pkg' => 0, 'qty' => $quantity / 1000, 'prc' => $price4 / 10000,
                'splyAmt' => $supply / 100, 'dcRt' => $discountRate / 100, 'dcAmt' => $discount / 100,
                'isrccCd' => null, 'isrccNm' => null, 'isrcRt' => 0, 'isrcAmt' => 0,
                'exciseTxCatCd' => null, 'tlCatCd' => null, 'iplCatCd' => null,
                'vatTaxblAmt' => ($gross - $tax) / 100, 'vatAmt' => $tax / 100,
                'exciseTaxblAmt' => 0, 'tlTaxblAmt' => 0, 'iplTaxblAmt' => 0,
                'iplAmt' => 0, 'tlAmt' => 0, 'exciseTxAmt' => 0, 'totAmt' => $gross / 100,
            ];
            // VSDC 1.0.11.6 aggregates category fields only from tagged lines.
            // Non-VAT lines have no VAT tag and still contribute to the invoice totals.
            if ($mapped['vatCatCd'] !== null) {
                $buckets[$category]['net'] += $gross - $tax;
                $buckets[$category]['tax'] += $tax;
            }
            $total += $gross; $taxTotal += $tax;
            if ($total > InvoiceAmounts::MAX_MINOR) throw new DomainException('Total exceeds supported bounds.');
        }
        if (count($seen) !== count($options['items'])) throw new DomainException('Mappings must contain exactly the selected original billing items.');
        if ($total !== $this->minor($document->total_minor) || $taxTotal !== $this->minor($document->tax_minor)
            || (!$credit && ($total !== $this->minor($invoice['total_minor']) || $taxTotal !== $this->minor($invoice['tax_minor'])))) {
            throw new DomainException('Document totals do not reconcile with frozen lines.');
        }
        foreach (ReferenceCatalog::TAX_FIELDS as $category => $field) {
            $payload['taxblAmt'.$field] = $buckets[$category]['net'] / 100;
            $payload['taxAmt'.$field] = $buckets[$category]['tax'] / 100;
        }
        $payload['totItemCnt'] = count($lines);
        $payload['totTaxblAmt'] = ($total - $taxTotal) / 100;
        $payload['totTaxAmt'] = $taxTotal / 100;
        $payload['totAmt'] = $total / 100;
        json_encode($payload, JSON_THROW_ON_ERROR);
        return $payload;
    }

    private function categoryMatches(?string $billing, string $vat): bool
    {
        $allowed = ['standard' => ['A'], 'zero_rated' => ['C1', 'C2', 'C3'], 'exempt' => ['D'], 'non_vat' => ['TOT']];
        // Legacy snapshots without a semantic category require the explicit mapping and rate.
        if ($billing === null || $billing === '') return true;
        return in_array($vat, $allowed[$billing] ?? (in_array($billing, ['A', 'C1', 'C2', 'C3', 'D', 'E'], true) ? [$billing] : []), true);
    }

    private function sameMapping(array $mapping, array $original): void
    {
        foreach (['itemCd', 'itemClsCd', 'pkgUnitCd', 'qtyUnitCd', 'vatCatCd'] as $key) {
            if (!array_key_exists($key, $mapping) || !array_key_exists($key, $original) || $mapping[$key] !== $original[$key]) {
                throw new DomainException('Credit mapping differs from the accepted original payload.');
            }
        }
    }

    private function payloadQuantity(array $item): int
    {
        $value = $item['qty'] ?? null;
        if (!is_numeric($value) || !is_finite((float) $value)) throw new DomainException('Missing frozen credit quantity.');
        return InvoiceAmounts::quantity((string) $value);
    }

    private function payloadMinor(array $item, string $field): int
    {
        $value = $item[$field] ?? null;
        if (!is_numeric($value) || !is_finite((float) $value)) throw new DomainException('Invalid frozen monetary amount.');
        return InvoiceAmounts::decimal((string) $value);
    }

    private function submissionPayload(int $documentId, int $deviceId, bool $accepted = false): array
    {
        $row = DB::table('zra_submissions')->where('document_id', $documentId)->first();
        if (!$row || (int) $row->device_id !== $deviceId || $row->environment !== 'sandbox'
            || ($accepted && $row->state !== 'accepted') || $row->state === 'cancelled') {
            throw new DomainException('Credit requires a frozen submission with quantities; reconcile pending reservations first.');
        }
        try {
            $json = Crypt::decryptString($row->payload);
            if (!hash_equals($row->payload_hash, hash('sha256', $json))) throw new DomainException('Frozen submission fingerprint mismatch.');
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException $error) {
            throw new DomainException('The frozen submission cannot be read.');
        }
        if (!is_array($payload['itemList'] ?? null)) throw new DomainException('Frozen submission has no items.');
        return $payload;
    }

    private function minor($value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^(0|[1-9][0-9]{0,11})$/D', (string) $value)
            || $value > InvoiceAmounts::MAX_MINOR) throw new DomainException('Invalid bounded integer in fiscal snapshot.');
        return (int) $value;
    }

    private function quantity(array $line): int
    {
        $quantity = $this->minor($line['quantity_thousandths'] ?? null);
        if ($quantity <= 0 || $quantity > 10000000) throw new DomainException('Original snapshot quantity is missing or unsupported.');
        return $quantity;
    }

    private function text($value, int $length, string $field): string
    {
        if (!is_string($value) || trim($value) === '' || $value !== trim($value) || mb_strlen($value) > $length) throw new DomainException('Provide a valid '.$field.'.');
        return $value;
    }

    private function date(string $value): string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
        if (!$date || $date->format('Y-m-d H:i:s') !== $value) throw new DomainException('A precise frozen fiscal timestamp is required.');
        return $date->format('YmdHis');
    }
}
