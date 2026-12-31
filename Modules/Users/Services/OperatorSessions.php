<?php

namespace Modules\Users\Services;

use App\Models\User;
use App\Support\MobileRelease;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Production operator sessions are isolated from QA credentials and browser cookies. */
final class OperatorSessions
{
    private const LIFETIME = 2592000;

    private static function key(string $role, string $token): string
    {
        return hash('sha256', 'nwc-production:'.$role.':'.$token);
    }

    private static function guard(string $role): void
    {
        abort_unless(app()->environment('production') && MobileRelease::sessions()
            && in_array($role, ['agent', 'driver'], true), 404);
    }

    public static function issue(string $role, User $user, int $version): array
    {
        self::guard($role);
        abort_unless($version > 0 && app(MobileAccess::class)->version($user, $role) === $version, 403);
        $token = Str::random(64);
        DB::table('mobile_operator_sessions')->insert([
            'device_hash'=>self::key($role, $token), 'user_id'=>$user->id, 'role'=>$role,
            'access_version'=>$version, 'password_binding'=>hash('sha256', $user->password),
            'created_at'=>now(), 'updated_at'=>now(), 'expires_at'=>now()->addSeconds(self::LIFETIME),
        ]);
        return ['role'=>$role, 'access_token'=>$token, 'token_type'=>'Bearer',
            'expires_in'=>self::LIFETIME, 'remembered'=>true];
    }

    public static function lookup(string $role, string $token): ?object
    {
        self::guard($role);
        return DB::table('mobile_operator_sessions')->where('role', $role)
            ->where('device_hash', self::key($role, $token))->where('expires_at', '>', now())->first();
    }

    public static function revoke(string $role, string $token): void
    {
        self::guard($role);
        DB::table('mobile_operator_sessions')->where('role', $role)
            ->where('device_hash', self::key($role, $token))->delete();
    }
}
