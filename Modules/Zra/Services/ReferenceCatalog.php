<?php

namespace Modules\Zra\Services;

use DomainException;
use Illuminate\Support\Facades\DB;

/** Read-only view of the latest baseline fetched by DeviceSetup; never fetches remotely. */
final class ReferenceCatalog
{
    public const TAX_FIELDS = [
        'A' => 'A', 'B' => 'B', 'C1' => 'C1', 'C2' => 'C2', 'C3' => 'C3', 'D' => 'D',
        'RVAT' => 'Rvat', 'E' => 'E', 'F' => 'F', 'IPL1' => 'Ipl1', 'IPL2' => 'Ipl2',
        'TL' => 'Tl', 'ECM' => 'Ecm', 'EXEEG' => 'Exeeg', 'TOT' => 'Tot',
    ];

    private array $classes;
    private array $classifications;

    public function __construct(int $deviceId)
    {
        $this->classes = $this->baseline($deviceId, 'codes', 'clsList');
        $this->classifications = $this->baseline($deviceId, 'classifications', 'itemClsList');
    }

    private function baseline(int $deviceId, string $dataset, string $key): array
    {
        $row = DB::table('zra_reference_responses')->where('device_id', $deviceId)
            ->where('dataset', $dataset)->orderByDesc('id')->first();
        $baselines = $dataset === 'classifications' ? ['20160523000000', '20231215000000'] : ['20231215000000'];
        if (!$row || !in_array($row->requested_since, $baselines, true)) {
            throw new DomainException('Synchronize a complete '.$dataset.' baseline for this device first.');
        }
        try { $body = json_decode($row->response, true, 512, JSON_THROW_ON_ERROR); }
        catch (\Throwable $e) { throw new DomainException('Invalid synchronized '.$dataset.' response.', 0, $e); }
        if (($body['resultCd'] ?? null) !== '000' || !is_array($body['data'][$key] ?? null)
            || !preg_match('/^[0-9]{14}$/D', $body['resultDt'] ?? '')
            || $body['resultDt'] !== $row->response_date) {
            throw new DomainException('Incomplete synchronized '.$dataset.' response.');
        }
        return $body['data'][$key];
    }

    public function code(string $class, string $code): array
    {
        $matches = [];
        foreach ($this->classes as $group) {
            if ((string) ($group['cdCls'] ?? '') !== $class) continue;
            foreach ($group['dtlList'] ?? [] as $entry) {
                if ((string) ($entry['cd'] ?? '') === $code) {
                    // Standard-code v1.0.8 responses omit useYn; membership denotes availability.
                    // Where a server supplies activity flags, never ignore a deactivation.
                    if (($group['useYn'] ?? 'Y') !== 'Y' || ($entry['useYn'] ?? 'Y') !== 'Y') {
                        throw new DomainException('Inactive reference code '.$class.'/'.$code.'.');
                    }
                    $matches[] = $entry;
                }
            }
        }
        if (count($matches) !== 1) throw new DomainException('Missing or ambiguous synchronized code '.$class.'/'.$code.'.');
        return $matches[0];
    }

    /** The extracted contract names these groups but does not assign their numeric class IDs. */
    public function namedCode(array $names, string $code): array
    {
        $groups = array_values(array_filter($this->classes, static function ($group) use ($names) {
            return in_array(strtolower(trim($group['cdClsNm'] ?? '')), array_map('strtolower', $names), true);
        }));
        if (count($groups) !== 1) throw new DomainException('Missing or ambiguous reference group: '.$names[0].'.');
        return $this->code((string) $groups[0]['cdCls'], $code);
    }

    public function classification(string $code, string $vat): void
    {
        $matches = array_values(array_filter($this->classifications, static fn ($row) => ($row['itemClsCd'] ?? null) === $code));
        if (count($matches) !== 1 || !self::selectableClassification($matches[0])) {
            throw new DomainException('Select an active commodity classification from the synchronized list.');
        }
        $tax = $matches[0]['taxTyCd'] ?? null;
        if ($vat !== 'TOT' && $tax !== null && $tax !== '' && $tax !== $vat) {
            throw new DomainException('Classification tax category does not match the service mapping.');
        }
    }

    public static function selectableClassification(array $row): bool
    {
        $level = (int) ($row['itemClsLvl'] ?? 0);
        return ($row['useYn'] ?? null) === 'Y'
            && ($level === 4 || ($level === 5 && preg_match('/^[0-9]{10}$/D', $row['itemClsCd'] ?? '')));
    }

    /** Rates in basis points. Unavailable F is an unused field for supported service sales. */
    public function taxRates(): array
    {
        $rates = [];
        $groups = array_column($this->classes, null, 'cdCls');
        $legacyVatCodes = array_column($groups['04']['dtlList'] ?? [], 'cd');
        $levyGroups = ['IPL1'=>'61', 'IPL2'=>'61', 'TL'=>'62', 'ECM'=>'60', 'EXEEG'=>'60'];
        foreach (self::TAX_FIELDS as $code => $field) {
            if ($code === 'F' && !in_array($code, $legacyVatCodes, true)) {
                $rates[$code] = 0;
                continue;
            }
            $levyGroup = $levyGroups[$code] ?? '04';
            $entry = $this->code(isset($groups[$levyGroup]) ? $levyGroup : '04', $code);
            $value = $entry['userDfnCd1'] ?? $entry['userDfnNm1'] ?? null;
            if (is_float($value) && is_finite($value)) $value = (string) $value;
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,2})(?:\.([0-9]{1,2}))?$/D', (string) $value, $m)) {
                throw new DomainException('A synchronized numeric tax rate is required for '.$code.'.');
            }
            $rates[$code] = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
            if ($rates[$code] > 10000) throw new DomainException('Unsupported tax rate for '.$code.'.');
        }
        return $rates;
    }
}
