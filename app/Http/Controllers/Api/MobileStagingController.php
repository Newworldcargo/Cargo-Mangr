<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class MobileStagingController
{
    private const TTL = 28800;

    private function guard(string $role): void
    {
        abort_unless(app()->environment('staging', 'testing') && in_array($role, ['agent', 'driver'], true), 404);
        abort_if(app()->environment('staging') && in_array(config('cache.default'), ['null', 'array'], true), 503);
    }

    private function eligible($user, string $role): bool
    {
        if (!$user || !$user->verified || !in_array((string) $user->id, config('mobile_staging.'.$role, []), true)) {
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
        $input = $request->validate([
            'email' => 'required|string|email|max:255',
            'password' => 'required|string|max:512',
        ]);
        $user = DB::table('users')->where('email', $input['email'])->first();
        if (!$this->eligible($user, $role) || !Hash::check($input['password'], $user->password)) {
            return response()->json(['message' => 'Invalid staging credentials or role.'], 401);
        }

        $token = Str::random(64);
        $saved = Cache::put($this->key($role, $token), [
            'id' => $user->id, 'binding' => hash('sha256', $user->password),
        ], self::TTL);
        abort_unless($saved, 503);

        return response()->json(['data' => [
            'role' => $role, 'access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => self::TTL,
        ]])->header('Cache-Control', 'no-store');
    }

    public function me(Request $request, string $role)
    {
        $this->guard($role);
        $session = Cache::get($this->key($role, (string) $request->bearerToken()));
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
        Cache::forget($key);
        abort_if(Cache::has($key), 503);
        return response()->noContent();
    }
}
