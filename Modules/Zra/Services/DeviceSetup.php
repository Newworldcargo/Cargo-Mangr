<?php

namespace Modules\Zra\Services;

use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Modules\Cargo\Services\BranchAccessService;

final class DeviceSetup
{
    public function __construct(private VsdcClient $client) {}

    public function initialize(int $deviceId, User $actor): void
    {
        $this->authorize($actor);
        $device = DB::transaction(function () use ($deviceId) {
            $device = DB::table('zra_devices')->where('id', $deviceId)->lockForUpdate()->first();
            if (!$device || $device->environment !== config('zra.environment')) throw new DomainException('Select a device in the configured environment.');
            if ($device->state === 'initialized') return null;
            if ($device->state !== 'uninitialized') throw new DomainException('This device needs reconciliation before initialization can be retried.');
            if (!config('zra.enabled')) throw new DomainException('ZRA setup is disabled.');
            if (!preg_match('/^[0-9]{10}$/D', $device->tpin) || !preg_match('/^[0-9]{3}$/D', $device->bhf_id) || trim($device->serial_number) === '') throw new DomainException('Complete the ZRA-assigned device details.');
            DB::table('zra_devices')->where('id', $deviceId)->update(['state' => 'initializing', 'updated_at' => now()]);
            return $device;
        });
        if (!$device) return;
        try {
            $body = $this->client->request('initialize', ['tpin' => $device->tpin, 'bhfId' => $device->bhf_id, 'dvcSrlNo' => $device->serial_number], $device);
            $info = $body['data']['info'] ?? null;
            if (!is_array($info) || !is_string($info['sdcId'] ?? null) || trim($info['sdcId']) === ''
                || (isset($info['tpin']) && $info['tpin'] !== $device->tpin)
                || (isset($info['tin']) && $info['tin'] !== $device->tpin)
                || (isset($info['bhfId']) && $info['bhfId'] !== $device->bhf_id)) {
                throw new DomainException('The device response is incomplete or belongs to another registration.');
            }
            DB::table('zra_devices')->where('id', $deviceId)->update([
                'initialization' => Crypt::encryptString(json_encode($body, JSON_THROW_ON_ERROR)),
                'sdc_id' => $info['sdcId'], 'state' => 'initialized', 'initialized_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Throwable $error) {
            DB::table('zra_devices')->where('id', $deviceId)->where('state', 'initializing')->update(['state' => 'uncertain', 'updated_at' => now()]);
            throw new DomainException('Device setup could not be confirmed. Reconcile the device with ZRA before trying again.');
        }
    }

    public function synchronize(int $deviceId, string $dataset, User $actor): void
    {
        $this->authorize($actor);
        if (!in_array($dataset, ['codes', 'classifications'], true)) throw new DomainException('Unsupported reference dataset.');
        $device = DB::table('zra_devices')->where('id', $deviceId)->first();
        if (!$device || $device->state !== 'initialized' || $device->environment !== config('zra.environment')) throw new DomainException('Initialize the device in the configured environment first.');
        $since = $dataset === 'classifications' ? '20160523000000' : '20231215000000';
        $identity = ['tpin' => $device->tpin, 'bhfId' => $device->bhf_id];
        $body = $dataset === 'classifications'
            ? $this->classificationBaseline($identity, $since, $device)
            : $this->client->request('codes', $identity + ['lastReqDt' => $since], $device);
        $key = $dataset === 'codes' ? 'clsList' : 'itemClsList';
        $rows = $body['data'][$key] ?? null;
        if (!is_array($rows) || !$rows || !$this->validCursor($body['resultDt'] ?? null)) {
            throw new DomainException('ZRA returned an incomplete reference dataset.');
        }
        DB::table('zra_reference_responses')->insert([
            'device_id' => $deviceId, 'dataset' => $dataset, 'requested_since' => $since,
            'response_date' => $body['resultDt'], 'response' => json_encode($body, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    private function classificationBaseline(array $identity, string $since, ?object $device = null): array
    {
        $cursor = $since;
        $classifications = [];
        $lastPage = null;

        // Persist one usable catalogue only after all pages have been received.
        for ($pageNumber = 1; $pageNumber <= 100; $pageNumber++) {
            $page = $this->client->exchange('classifications', $identity + ['lastReqDt' => $cursor], null, $device);
            if ($page['resultCd'] === '001' && $lastPage !== null && in_array($page['data'] ?? null, [null, []], true)) {
                $lastPage['data']['itemClsList'] = array_values($classifications);
                return $lastPage;
            }

            $items = $page['data']['itemClsList'] ?? null;
            $nextCursor = $page['resultDt'] ?? null;
            if ($page['resultCd'] !== '000' || !is_array($items)
                || !$this->validCursor($nextCursor) || $nextCursor < $cursor) {
                throw new DomainException('ZRA did not return a complete classification page.');
            }

            foreach ($items as $item) {
                $code = $item['itemClsCd'] ?? null;
                if (!is_string($code) || trim($code) === '') {
                    throw new DomainException('ZRA returned a classification without a code.');
                }
                $classifications[$code] = $item;
            }
            if (count($items) < 1000) {
                $page['data']['itemClsList'] = array_values($classifications);
                return $page;
            }
            if ($nextCursor <= $cursor) {
                throw new DomainException('ZRA classification paging did not advance. The previous catalogue is still in use.');
            }
            $cursor = $nextCursor;
            $lastPage = $page;
        }

        throw new DomainException('ZRA classification synchronization exceeded the page limit.');
    }

    private function validCursor(mixed $value): bool
    {
        if (!is_string($value) || !preg_match('/^[0-9]{14}$/D', $value)) return false;
        $date = \DateTimeImmutable::createFromFormat('!YmdHis', $value);
        return $date && $date->format('YmdHis') === $value;
    }

    private function authorize(User $actor): void
    {
        if (!app(BranchAccessService::class)->isTopAdmin($actor)) throw new DomainException('Only a system administrator may configure fiscal devices.');
    }
}
