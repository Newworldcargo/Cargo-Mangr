<?php

namespace App\Support;

final class MobileRelease
{
    private static function production(string $feature): bool
    {
        $origin = config('mobile_release.origin');
        return app()->environment('production') && config('app.debug') === false
            && config('mobile_release.'.$feature) === true
            && is_string($origin) && preg_match('~^https://[a-z0-9.-]+$~D', $origin)
            && filter_var($origin, FILTER_VALIDATE_URL)
            && $origin !== 'https://staging.newworldcargo.com'
            && rtrim((string) config('app.url'), '/') === $origin;
    }

    public static function accessAdmin(): bool
    {
        return app()->environment('staging', 'testing') || self::production('access_admin');
    }

    public static function sessions(): bool
    {
        // Revocation must remain available whenever new sessions are allowed.
        return app()->environment('staging', 'testing')
            || (self::production('access_admin') && self::production('operator_sessions'));
    }

    public static function operatorReads(): bool
    {
        return self::sessions() && self::production('operator_reads')
            && !in_array(config('cache.default'), ['null','array'], true);
    }
}
