<?php

namespace App\Http\Controllers\Api;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Services\Portal\PortalAccountIdentifier;
use Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;

final class MobileStagingController
{
    private function guard(string $role): void
    {
        abort_unless(app()->environment('staging', 'testing') && in_array($role, ['agent', 'driver'], true), 404);
        abort_if(app()->environment('staging') && in_array(config('cache.default'), ['null', 'array'], true), 503);
    }

    private function eligible($user, string $role): bool
    {
        if (!$user || !$user->verified || !in_array((int) $user->role, [2, 4, 5], true)
            || !in_array((string) $user->id, config('mobile_staging.'.$role, []), true)) {
            return false;
        }
        return $role === 'agent' || ((int) $user->role === 5 &&
            DB::table('drivers')->where('user_id', $user->id)->exists());
    }

    private function key(string $role, string $token): string
    {
        return 'nwc-staging:'.$role.':'.hash('sha256', $token);
    }

    public function login(Request $request, string $role)
    {
        $this->guard($role);
        // Accept older staging builds while clients migrate to the portal contract.
        if (!$request->has('identifier') && $request->has('email')) {
            $request->merge(['identifier' => $request->input('email')]);
        }
        $input = $request->validate([
            'identifier' => 'required|string|max:255',
            'password' => 'required|string|max:512',
        ]);
        $user = app(PortalAccountIdentifier::class)->find($input['identifier']);
        if (!$this->eligible($user, $role) || !Hash::check($input['password'], $user->password)) {
            return response()->json(['message' => 'Invalid staging credentials or role.'], 401);
        }

        $token = Str::random(64);
        StagingDeviceGrant::issue($role, $token, $user);

        return response()->json(['data' => [
            'role' => $role, 'access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => null, 'remembered' => true,
        ]])->header('Cache-Control', 'no-store');
    }

    private function recoveryUser(string $identifier, string $role)
    {
        $user = app(PortalAccountIdentifier::class)->find($identifier);
        // Only approved staging staff, partners and drivers. Keep admin recovery on the web.
        return $this->eligible($user, $role) ? $user : null;
    }

    public function forgot(Request $request, string $role)
    {
        $this->guard($role);
        $input = $request->validate(['identifier' => 'required|string|max:255']);
        $user = $this->recoveryUser($input['identifier'], $role);
        if ($user) {
            try {
                app(PortalPasswordChallenge::class)->send($user);
            } catch (\Throwable $error) {
                logger()->warning('Staging mobile password recovery delivery failed.');
            }
        }
        return response()->json(['data' => null])->header('Cache-Control', 'no-store');
    }

    public function reset(Request $request, string $role)
    {
        $this->guard($role);
        $input = $request->validate([
            'identifier' => 'required|string|max:255',
            'code' => 'required|string|digits:6',
            'password' => 'required|string|min:8|max:512|confirmed',
        ]);
        $invalid = response()->json(['message' => 'Invalid or expired code.'], 422);
        $user = $this->recoveryUser($input['identifier'], $role);
        if (!$user) {
            return $invalid;
        }
        $lock = Cache::lock('portal-password-reset:'.$user->id, 15);
        if (!$lock->get()) {
            return response()->json(['message' => 'Please retry shortly.'], 409);
        }
        try {
            if (!app(PortalPasswordChallenge::class)->consume($user, $input['code'])) {
                return $invalid;
            }
            DB::transaction(function () use ($user, $input) {
                $user->forceFill([
                    'password' => Hash::make($input['password']),
                    'remember_token' => Str::random(60),
                    'otp' => null, 'otp_expires_at' => null,
                ])->saveOrFail();
                DB::table('customer_portal_bff_sessions')->where('user_id', $user->id)
                    ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
                // Existing mobile tokens fail the password binding check on their next request.
            });
            event(new PasswordReset($user));
            return response()->json(['data' => null])->header('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }
    }

    public function me(Request $request, string $role)
    {
        $this->guard($role);
        $token = (string) $request->bearerToken();
        $grant = StagingDeviceGrant::lookup($role, $token);
        // Existing cache-only sessions retain their original lifetime.
        $session = $grant ? ['id' => $grant->user_id, 'binding' => $grant->password_binding]
            : Cache::get($this->key($role, $token));
        $user = $session ? DB::table('users')->find($session['id']) : null;
        if (!$this->eligible($user, $role) || !hash_equals($session['binding'], hash('sha256', $user->password))) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        return response()->json(['data' => ['role' => $role, 'user_id' => $user->id]])
            ->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request, string $role)
    {
        $this->guard($role);
        $key = $this->key($role, (string) $request->bearerToken());
        StagingDeviceGrant::revoke($role, (string) $request->bearerToken());
        Cache::forget($key);
        abort_if(Cache::has($key), 503);
        return response()->noContent();
    }
}
