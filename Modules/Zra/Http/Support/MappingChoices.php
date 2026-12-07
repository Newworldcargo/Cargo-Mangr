<?php

namespace Modules\Zra\Http\Support;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Zra\Services\ReferenceCatalog;

/** Display-only projection of synchronized references; the builder revalidates every choice. */
final class MappingChoices
{
    public function forDevice(int $device): array
    {
        $catalog = new ReferenceCatalog($device);
        $catalog->taxRates();
        $codes = $this->rows($device, 'codes', 'clsList');
        $classifications = $this->rows($device, 'classifications', 'itemClsList');
        $choices = ['payment' => [], 'refund' => [], 'package' => [], 'quantity' => [], 'vat' => [], 'classification' => []];
        foreach ($codes as $group) {
            $class = (string) ($group['cdCls'] ?? '');
            $name = strtolower(trim($group['cdClsNm'] ?? ''));
            $target = ['17' => 'package', '10' => 'quantity', '04' => 'vat'][$class] ?? null;
            if (in_array($name, ['payment method', 'payment type'], true)) $target = 'payment';
            if (in_array($name, ['credit note reason', 'credit note reason code', 'refund reason'], true)) $target = 'refund';
            if (!$target) continue;
            foreach ($group['dtlList'] ?? [] as $row) {
                $code = (string) ($row['cd'] ?? '');
                if ($target === 'vat' && !in_array($code, ['A', 'C2', 'C3', 'D', 'E', 'TOT'], true)) continue;
                try { $catalog->code($class, $code); } catch (DomainException $e) { continue; }
                $choices[$target][$code] = (string) ($row['cdNm'] ?? $code);
            }
        }
        foreach ($classifications as $row) {
            if (!ReferenceCatalog::selectableClassification($row)) continue;
            $code = (string) ($row['itemClsCd'] ?? '');
            if ($code !== '') $choices['classification'][$code] = (string) ($row['itemClsNm'] ?? $code);
        }
        foreach (['payment', 'package', 'quantity', 'vat', 'classification'] as $required) {
            if (!$choices[$required]) throw new DomainException('Incomplete mapping references.');
        }
        return $choices;
    }

    private function rows(int $device, string $dataset, string $key): array
    {
        $response = DB::table('zra_reference_responses')->where('device_id', $device)->where('dataset', $dataset)->orderByDesc('id')->value('response');
        return json_decode($response, true, 512, JSON_THROW_ON_ERROR)['data'][$key];
    }
}
