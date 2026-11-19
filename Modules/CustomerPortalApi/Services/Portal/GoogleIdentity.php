<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use UnexpectedValueException;

class GoogleIdentity
{
    public function verify(string $credential, string $nonce, string $clientId): array
    {
        // Marketplace uses the same Google signing certificates and JWT library.
        $certificates = Cache::remember('portal.google.certificates', 300, function () {
            try {
                $response = Http::acceptJson()->timeout(5)->withOptions(['allow_redirects' => false])
                    ->get('https://www.googleapis.com/oauth2/v1/certs');
            } catch (\Illuminate\Http\Client\ConnectionException $error) {
                throw new RuntimeException('Google signing certificates unavailable', 0, $error);
            }
            if (!$response->successful() || !is_array($response->json()) || !$response->json()) {
                throw new RuntimeException('Google signing certificates unavailable');
            }
            return $response->json();
        });

        $keys = [];
        foreach ($certificates as $id => $certificate) {
            if (is_string($certificate)) {
                $keys[$id] = new Key($certificate, 'RS256');
            }
        }
        try {
            $claims = (array) JWT::decode($credential, $keys);
        } catch (\LogicException | \UnexpectedValueException $error) {
            throw new UnexpectedValueException('Invalid Google credential', 0, $error);
        }

        $email = $claims['email'] ?? null;
        if (!in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            || ($claims['aud'] ?? null) !== $clientId
            || (isset($claims['azp']) && $claims['azp'] !== $clientId)
            || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
            || !is_int($claims['iat'] ?? null) || $claims['iat'] > time()
            || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])
            || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
            || ($claims['email_verified'] ?? null) !== true
            || !is_string($email) || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UnexpectedValueException('Invalid Google identity claims');
        }

        return $claims;
    }
}
