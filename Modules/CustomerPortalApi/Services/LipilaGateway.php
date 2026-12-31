<?php

namespace Modules\CustomerPortalApi\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class LipilaGateway
{
    public static function normalizePhone($value): ?string
    {
        if (!is_string($value) || !preg_match('/^[+0-9 ()-]{8,30}$/D', $value)) return null;
        $digits = preg_replace('/\D/', '', $value);
        return preg_match('/^0[79][0-9]{8}$/D', $digits) ? '260'.substr($digits, 1) : $digits;
    }

    public static function collectionInputRules(string $method): array
    {
        $rules = ['phone' => ['required', 'string', 'regex:/^260[79][0-9]{8}$/']];
        if ($method !== 'card') return $rules;

        $rules['phone'] = ['required', 'string', 'regex:/^[1-9][0-9]{7,14}$/'];
        foreach (['firstName', 'lastName', 'city', 'address', 'zip'] as $field) {
            $rules['billing.'.$field] = ['required', 'string', 'max:150'];
        }
        $rules['billing.country'] = ['required', 'regex:/^[A-Z]{2}$/'];
        $rules['billing.email'] = ['required', 'email', 'max:150'];
        return $rules;
    }

    protected function setting(string $key)
    {
        return config('lipila.'.$key);
    }

    public function endpoint(): string
    {
        return (string) $this->setting('base_url');
    }

    public function ready(): bool
    {
        return (bool) config('lipila.enabled') && $this->configured();
    }

    public function configured(): bool
    {
        return in_array(rtrim((string) $this->setting('base_url'), '/'), ['https://api.lipila.dev', 'https://api.lipila.io', 'https://blz.lipila.io'], true)
            && trim((string) $this->setting('secret_key')) !== ''
            && strlen((string) base64_decode((string) $this->setting('webhook_secret'), true)) === 32;
    }

    private function http()
    {
        if (!$this->configured()) throw new \RuntimeException('Lipila is not configured.');
        $url = rtrim((string) $this->setting('base_url'), '/');
        if (!in_array($url, ['https://api.lipila.dev', 'https://api.lipila.io', 'https://blz.lipila.io'], true)) {
            throw new \RuntimeException('Invalid Lipila endpoint.');
        }
        return Http::baseUrl($url)->acceptJson()->timeout(20)
            ->withOptions(['allow_redirects' => false, 'connect_timeout' => 5])
            ->withHeaders(['x-api-key' => $this->setting('secret_key')]);
    }

    public function collect(array $payload, ?array $customer = null): array
    {
        if (!$this->ready()) throw new \RuntimeException('New Lipila collections are disabled.');
        $body = $customer ? ['customerInfo' => $customer, 'collectionRequest' => $payload + [
            'backUrl' => config('lipila.return_url'), 'referenceData' => $payload['referenceId'],
        ]] : $payload;
        // Never retry collection POSTs: a timeout can happen after the wallet was charged.
        $response = $this->http()->asJson()->withHeaders(['callbackUrl' => $this->setting('callback_url')])
            ->post('/api/v1/collections/' . ($customer ? 'card' : 'mobile-money'), $body);
        return ['accepted' => $response->successful(), 'data' => is_array($response->json()) ? $response->json() : []];
    }

    public function status(string $reference): ?array
    {
        $response = $this->http()->get('/api/v1/collections/check-status', ['referenceId' => $reference]);
        return $response->successful() && is_array($response->json()) ? $response->json() : null;
    }

    public function checkoutUrl($url): ?string
    {
        if (!is_string($url)) return null;
        $parts = parse_url($url);
        return $parts && ($parts['scheme'] ?? '') === 'https' && !isset($parts['user']) && !isset($parts['pass'])
            && !isset($parts['port']) && in_array($parts['host'] ?? '', config('lipila.checkout_hosts', []), true) ? $url : null;
    }

    public function verifyWebhook(Request $request): bool
    {
        $secret = base64_decode((string) $this->setting('webhook_secret'), true);
        $id = (string) $request->header('webhook-id');
        $timestamp = (string) $request->header('webhook-timestamp');
        if (!$secret || strlen($secret) !== 32 || $id === '' || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) return false;
        $expected = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $request->getContent(), $secret, true));
        foreach (explode(' ', (string) $request->header('webhook-signature')) as $signature) {
            if (hash_equals($expected, trim($signature))) return true;
        }
        return false;
    }
}
