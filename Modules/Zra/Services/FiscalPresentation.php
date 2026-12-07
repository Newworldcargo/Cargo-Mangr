<?php

namespace Modules\Zra\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class FiscalPresentation
{
    public function forInvoice(int $invoiceId): ?array
    {
        if (!app('modules')->find('Zra')?->isEnabled() || !Schema::hasTable('zra_documents')) return null;
        $environment = config('zra.environment', 'sandbox');
        $query = DB::table('zra_documents')->where('invoice_id', $invoiceId)->where('kind', 'invoice');
        if (Schema::hasColumn('zra_documents', 'environment')) $query->where('environment', $environment);
        $document = $query->first();
        if (!$document) return null;
        $result = ['state' => $document->state, 'environment' => $environment, 'sdc_id' => null, 'receipt_number' => null,
            'signature' => null, 'qr_url' => null, 'published_at' => null, 'internal_number' => null];
        if ($document->state !== 'accepted') return $result;
        if (!$document->fiscal_response) return array_merge($result, ['state'=>'unverified']);
        try {
            $body = json_decode(Crypt::decryptString($document->fiscal_response), true, 512, JSON_THROW_ON_ERROR);
            $data = FiscalConfirmation::validate($body, $environment);
            if ($data['sdcId'] !== $document->sdc_id || (string) $data['rcptNo'] !== (string) $document->receipt_number) {
                return array_merge($result, ['state'=>'unverified']);
            }
            $snapshot = app(FiscalPreparation::class)->snapshot($document);
            $frozen = $snapshot['invoice'] ?? [];
            if ((int)($frozen['id'] ?? 0) !== $invoiceId || ($frozen['currency'] ?? null) !== $document->currency
                || (int)($frozen['total_minor'] ?? -1) !== (int)$document->total_minor) return array_merge($result, ['state'=>'unverified']);
            $issuer = json_decode($frozen['issuer_snapshot'] ?? '{}', true);
            $taxReady = !empty($issuer['name']) && !empty($issuer['address']) && preg_match('/^[0-9]{10}$/D', $issuer['tpin'] ?? '');
            $published = \DateTimeImmutable::createFromFormat('!YmdHis', $data['vsdcRcptPbctDate']);
            $qr = app(FiscalQr::class)->png($data['qrCodeUrl']);
            if (!$qr) return array_merge($result, ['state'=>'unverified']);
            return array_merge($result, ['tax_invoice_ready'=>(bool)$taxReady, 'qr_image'=>'data:image/png;base64,'.$qr,
                'internal_data'=>$data['intrlData'], 'machine_number'=>$data['mrcNo'], 'snapshot'=>$snapshot,
                'sdc_id' => $document->sdc_id, 'receipt_number' => $document->receipt_number,
                'signature' => $data['rcptSign'], 'qr_url' => $data['qrCodeUrl'],
                'published_at' => $published->format('Y-m-d H:i:s'), 'internal_number' => $snapshot['invoice']['number'] ?? null]);
        } catch (\Throwable $error) {
            return array_merge($result, ['state'=>'unverified']);
        }
    }
}
