<?php

namespace Modules\Zra\Services;

use DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;

/** Sandbox fiscal writes require a separate explicit switch; production remains blocked. */
final class VsdcClient
{
    private const PATHS = [
        'initialize' => '/initializer/selectInitInfo',
        'codes' => '/code/selectCodes',
        'classifications' => '/itemClass/selectItemsClass',
        'invoice' => '/trnsSales/selectInvoice',
        'sales' => '/trnsSales/saveSales',
    ];

    public static function pathFor(string $operation): ?string
    {
        return self::PATHS[$operation] ?? null;
    }

    public function request(string $operation, array $payload, ?object $device = null): array
    {
        $body = $this->exchange($operation, $payload, null, $device);
        if ($body['resultCd'] !== '000') {
            throw new DomainException('ZRA did not accept this request. Reference code: '.preg_replace('/[^a-zA-Z0-9]/', '', $body['resultCd']));
        }
        return $body;
    }

    public function exchange(string $operation, array $payload, ?int $evidenceId = null, ?object $device = null): array
    {
        if (!$device) return $this->transport($operation, $payload, $evidenceId);

        $id = DB::table('zra_endpoint_checks')->insertGetId([
            'branch_id'=>$device->branch_id, 'environment'=>$device->environment, 'origin'=>'setup',
            'reference'=>'Device #'.$device->id, 'endpoint'=>'POST '.self::pathFor($operation),
            'outcome'=>'started', 'started_at'=>now(),
        ]);
        try {
            return $this->transport($operation, $payload, null, $id);
        } catch (\Throwable $error) {
            DB::table('zra_endpoint_checks')->where('id', $id)->whereNull('finished_at')->update([
                'outcome'=>'failed', 'message'=>'The endpoint did not return a valid response.', 'finished_at'=>now(),
            ]);
            throw $error;
        }
    }

    private function transport(string $operation, array $payload, ?int $evidenceId, ?int $checkId = null): array
    {
        $path = self::pathFor($operation);
        if (!config('zra.enabled') || $path === null) {
            throw new DomainException('The requested ZRA operation is not enabled.');
        }
        if ($operation === 'sales' && (!config('zra.submissions_enabled') || config('zra.environment') !== 'sandbox')) {
            throw new DomainException('Fiscal submission is restricted to the explicitly enabled sandbox.');
        }
        $base = rtrim((string) config('zra.base_url'), '/');
        $url = parse_url($base);
        $localHttp = config('zra.allow_loopback_http', false) && ($url['scheme'] ?? '') === 'http' && ($url['host'] ?? '') === '127.0.0.1';
        if (!$url || (!(($url['scheme'] ?? '') === 'https') && !$localHttp) || empty($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            throw new DomainException('Configure a trusted HTTPS VSDC endpoint.');
        }
        // No automatic POST retries: a lost response does not prove an operation failed.
        $response = Http::acceptJson()->asJson()
            ->timeout((int) config('zra.timeout', 30))->withOptions(['allow_redirects' => false, 'connect_timeout' => (int) config('zra.connect_timeout', 5)])
            ->post($base.$path, $payload);
        $body = $response->json();
        if ($evidenceId !== null) SubmissionEvidence::response($evidenceId, $response->status(), $response->body());
        if ($checkId !== null) {
            $code = is_array($body) ? ($body['resultCd'] ?? null) : null;
            $code = is_string($code) && preg_match('/^[0-9]{3}$/D', $code) ? $code : null;
            $outcome = !$response->successful() || !$code ? 'failed' : match ($code) {
                '000' => 'succeeded',
                '001' => 'no_results',
                default => 'rejected',
            };
            DB::table('zra_endpoint_checks')->where('id', $checkId)->update([
                'outcome'=>$outcome, 'http_status'=>$response->status(), 'result_code'=>$code,
                'response'=>Crypt::encryptString($response->body()), 'finished_at'=>now(),
            ]);
        }
        if (!$response->successful() || !is_array($body) || !is_string($body['resultCd'] ?? null)) {
            throw new DomainException('ZRA did not return a valid confirmation. Review the connection before retrying.');
        }
        return $body;
    }
}
