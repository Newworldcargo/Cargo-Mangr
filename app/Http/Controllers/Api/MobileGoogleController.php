<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Http\Resources\AuthUserResource;
use Modules\CustomerPortalApi\Services\Portal\GoogleIdentity;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;
use Modules\CustomerPortalApi\Services\Portal\PortalResponse;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\MobileGoogleLink;

final class MobileGoogleController
{
    private function client(Request $request, string $role): string
    {
        abort_unless(app()->environment('staging') && StagingDeviceGrant::enabled()
            && app(PortalBffService::class)->isMobileRequest($request), 404);
        $id = trim((string) config('mobile_staging.google_clients.'.$role));
        abort_if($id === '' || config('app.debug')
            || in_array(config('cache.default'), ['null', 'array'], true), 503);
        return $id;
    }

    private function key(string $role, string $client, string $nonce): string
    {
        return 'mobile-google:'.$role.':'.hash('sha256', $client.'|'.$nonce);
    }

    public function challenge(Request $request, string $role): JsonResponse
    {
        $client = $this->client($request, $role);
        $nonce = Str::random(64);
        abort_unless(Cache::add($this->key($role, $client, $nonce), true, 300), 503);
        return PortalResponse::success($request, ['clientId' => $client, 'nonce' => $nonce])
            ->header('Cache-Control', 'no-store');
    }

    public function login(Request $request, string $role, GoogleIdentity $google, MobileGoogleLink $links): JsonResponse
    {
        $client = $this->client($request, $role);
        $input = $request->validate([
            'nonce' => 'required|string|size:64',
            'credential' => 'required|string|max:8192',
            'link' => 'sometimes|boolean',
            'password' => 'sometimes|string|max:512',
        ]);
        $key = $this->key($role, $client, $input['nonce']);
        $invalid = PortalResponse::problem($request, 'GOOGLE_CREDENTIAL_REJECTED',
            'Restart Google sign-in and try again.', 401);
        if (!Cache::has($key)) {
            return $invalid;
        }
        try {
            $claims = $google->verify($input['credential'], $input['nonce'], $client);
        } catch (\UnexpectedValueException $error) {
            return $invalid;
        } catch (\RuntimeException $error) {
            return PortalResponse::problem($request, 'GOOGLE_UNAVAILABLE',
                'Google sign-in is unavailable. Try your password.', 503, [], true);
        }
        if (!Cache::add($key.':used', true, 300)) {
            return $invalid;
        }
        Cache::forget($key);
        $account = $links->resolve($claims, $role, $request->boolean('link') ? ($input['password'] ?? null) : null);
        if (!$account) {
            return PortalResponse::problem($request, 'GOOGLE_ACCESS_REQUIRED',
                'Use your existing password and check access to this app before linking Google.', 403);
        }
        [$user, $version] = $account;
        if ($role !== 'customer') {
            return response()->json(['data' => StagingDeviceGrant::issueOperational($role, $user, $version)])
                ->header('Cache-Control', 'no-store');
        }

        // Issue a native session only. Never log the user into the web guard.
        $issued = app(PortalBffService::class)->issueMobileForUser($user, $request);
        return PortalResponse::success($request, (new AuthUserResource($user))->resolve($request), 200, [
            'mobileSession' => [
                'token' => $issued['token'], 'csrfToken' => $issued['csrf'],
                'expiresAt' => $issued['session']->expires_at->toIso8601String(),
            ],
        ])->header('Cache-Control', 'no-store');
    }
}
