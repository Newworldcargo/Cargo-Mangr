<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;

class ApplicantEmail
{
    // Staging confirms control of the QA inbox only. Never mark the user's phone
    // or the copied account's email verified through this channel.
    public static function binding(User $user): string
    {
        return hash_hmac('sha256', json_encode([$user->id, $user->email, config('mobile_staging.smtp.to')]),
            config('app.key'));
    }

    public static function verified(User $user, string $session): bool
    {
        return hash_equals(self::binding($user), (string) Cache::get($session.':email-proof'));
    }

    protected function deliver(User $user, string $code): void
    {
        StagingOtp::deliver($user, $code, 'application verification');
    }

    public function challenge(User $user, string $session, ?string $code): void
    {
        $key = $session.':email:'.self::binding($user);
        $lock = Cache::lock($key.':lock', 20);
        abort_unless($lock->get(), 429);
        try {
            if ($code === null) {
                $cooldown = 'application-email:'.$user->id;
                abort_unless(Cache::add($cooldown, true, 60), 429);
                $otp = (string) random_int(100000, 999999);
                try {
                    $this->deliver($user, $otp);
                } catch (\Throwable $error) {
                    Cache::forget($cooldown);
                    abort(503, 'Application email unavailable.');
                }
                abort_unless(Cache::put($key, ['hash' => Hash::make($otp), 'attempts' => 0,
                    'expires' => now()->timestamp + 600], 600), 503);
                return;
            }
            $pending = Cache::get($key);
            abort_unless($pending && $pending['expires'] > now()->timestamp && $pending['attempts'] < 5, 422);
            if (!Hash::check($code, $pending['hash'])) {
                ++$pending['attempts'];
                Cache::put($key, $pending, max(1, $pending['expires'] - now()->timestamp));
                abort(422, 'Invalid or expired code.');
            }
            Cache::forget($key);
            abort_unless(Cache::put($session.':email-proof', self::binding($user), 1800), 503);
        } finally {
            $lock->release();
        }
    }
}
