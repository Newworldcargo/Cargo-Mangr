<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;

final class MobileGoogleLink
{
    public function __construct(private MobileAccess $access, private PortalCustomerAccess $customers)
    {
    }

    /** Called with verified claims only. Never change the existing web provider or provision a role. */
    public function resolve(array $claims, string $role, ?string $linkPassword): ?array
    {
        return DB::transaction(function () use ($claims, $role, $linkPassword) {
            $email = strtolower($claims['email']);
            $matches = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->lockForUpdate()->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
            if (!$user || !$user->verified || !StagingOtp::approved($user)
                || ($user->provider_id && ($user->provider !== 'google' || $user->provider_id !== $claims['sub']))
                || User::where('provider', 'google')->where('provider_id', $claims['sub'])
                    ->where('id', '!=', $user->id)->exists()) {
                return null;
            }

            $version = null;
            if ($role === 'customer') {
                $client = $this->customers->clientFor($user);
                if (!$client || !StagingOtp::customer($user)) {
                    return null;
                }
                $user->setRelation('portalClient', $client);
            } else {
                $version = $this->access->version($user, $role);
                if (!$version) {
                    return null;
                }
            }

            $subject = hash('sha256', $claims['sub']);
            $address = hash('sha256', $email);
            $link = DB::table('staging_mobile_google_links')->where('user_id', $user->id)->first();
            if ($link) {
                if (!hash_equals($link->subject_hash, $subject) || !hash_equals($link->email_hash, $address)) {
                    return null;
                }
            } elseif (!$linkPassword || !$user->password || !Hash::check($linkPassword, $user->password)
                || !DB::table('staging_mobile_google_links')->insertOrIgnore([
                    'user_id' => $user->id, 'subject_hash' => $subject,
                    'email_hash' => $address, 'linked_at' => now(),
                ])) {
                return null;
            }
            return [$user, $version];
        });
    }
}
