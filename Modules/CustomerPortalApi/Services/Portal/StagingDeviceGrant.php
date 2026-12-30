<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

final class StagingDeviceGrant
{
    public static function enabled(): bool
    {
        return app()->environment('testing') || (app()->environment('staging') &&
            rtrim((string) config('app.url'), '/') === 'https://staging.newworldcargo.com');
    }

    private static function key(string $role, string $token): string
    {
        return hash('sha256', 'nwc-device:'.$role.':'.$token);
    }

    public static function issue(string $role, string $token, $user, $portalId = null, int $version = 0): void
    {
        abort_unless(self::enabled(), 503);
        abort_unless(DB::table('staging_mobile_grants')->insert([
            'device_hash' => self::key($role, $token),
            'user_id' => $user->id,
            'role' => $role,
            'password_binding' => hash('sha256', $user->password),
            'portal_session_id' => $portalId, 'access_version' => $version,
            'created_at' => now(), 'updated_at' => now(),
        ]), 503);
    }

    public static function issueOperational(string $role, User $user, int $version): array
    {
        abort_unless(in_array($role, ['agent', 'driver'], true), 404);
        $token = Str::random(64);
        self::issue($role, $token, $user, null, $version);

        return [
            'role' => $role, 'access_token' => $token, 'token_type' => 'Bearer',
            'expires_in' => null, 'remembered' => true,
        ];
    }

    public static function lookup(string $role, string $token, bool $lock = false)
    {
        if (!self::enabled() || $token === '') {
            return null;
        }
        return DB::table('staging_mobile_grants')->where('role', $role)
            // Locking read avoids opening a repeatable-read snapshot before the operator lock.
            ->when($lock, fn ($query) => $query->sharedLock())
            ->where('device_hash', self::key($role, $token))->first();
    }

    public static function matches($grant, $user): bool
    {
        return $grant && $user && (string) $grant->user_id === (string) $user->id
            && hash_equals($grant->password_binding, hash('sha256', $user->password));
    }

    public static function revoke(string $role, string $token): void
    {
        if (self::enabled()) {
            DB::table('staging_mobile_grants')->where('role', $role)
                ->where('device_hash', self::key($role, $token))->delete();
        }
    }
}
