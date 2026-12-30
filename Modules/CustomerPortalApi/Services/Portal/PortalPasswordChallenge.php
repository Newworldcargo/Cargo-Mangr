<?php

namespace Modules\CustomerPortalApi\Services\Portal;

use App\Mail\OTPMail;
use App\Models\User;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Illuminate\Support\Facades\{Cache, Hash, Mail};

class PortalPasswordChallenge
{
    private function key(User|StagingCustomerCredential $user): string
    {
        if ($user instanceof StagingCustomerCredential) {
            return 'customer-profile-reset:'.hash('sha256', json_encode([$user->id, $user->client_id, $user->email, $user->password]));
        }
        if (!app()->environment('staging')) return 'portal-password-challenge:'.$user->id;
        // An outstanding code must stop working after a password change in any app.
        return 'staging-account-recovery:v3:'.$user->id.':'
            .hash('sha256', json_encode([strtolower($user->email), $user->password]));
    }

    protected function sendStaging(User $user, string $code): void
    {
        StagingOtp::deliver($user, $code, 'password reset');
    }

    protected function sendProfile(StagingCustomerCredential $user, string $code): void
    {
        StagingOtp::deliver($user, $code, 'password reset');
    }

    public function send(User|StagingCustomerCredential $user): void
    {
        $staging = app()->environment('staging');
        if (!$staging && $user instanceof StagingCustomerCredential) return;
        if ($staging && !StagingOtp::approved($user)) return;
        if (($user instanceof User && !$user->verified) || !filter_var($user->email, FILTER_VALIDATE_EMAIL) || (!$staging && str_ends_with(strtolower($user->email), '.invalid'))) return;
        $key = $this->key($user);
        if (!Cache::add($key.':cooldown', true, 60)) return;
        $code = (string) random_int(100000, 999999);
        Cache::put($key, ['hash' => Hash::make($code), 'attempts' => 0, 'expires' => now()->addMinutes(10)->timestamp], 600);
        try {
            if ($user instanceof StagingCustomerCredential) {
                $this->sendProfile($user, $code);
                return;
            }
            if ($staging) {
                $this->sendStaging($user, $code);
                return;
            }
            // Historic phone contacts are not proof of phone ownership. Password
            // recovery uses the account email; account claiming is reviewed separately.
            Mail::to($user->email)->send(new OTPMail($code, $user->name));
        } catch (\Throwable $exception) {
            Cache::forget($key);
            if ($staging) Cache::forget($key.':cooldown');
            throw $exception;
        }
    }

    public function consume(User|StagingCustomerCredential $user, string $code): bool
    {
        if ($user instanceof StagingCustomerCredential && !StagingOtp::customer($user)) return false;
        if ($user instanceof User && app()->environment('staging') && (!$user->verified || !StagingOtp::approved($user))) return false;
        $key = $this->key($user);
        $challenge = Cache::get($key);
        if (!$challenge || $challenge['expires'] < now()->timestamp || $challenge['attempts'] >= 5) return false;
        if (!Hash::check($code, $challenge['hash'])) {
            $challenge['attempts']++;
            Cache::put($key, $challenge, max(1, $challenge['expires'] - now()->timestamp));
            return false;
        }
        Cache::forget($key);
        return true;
    }
}
