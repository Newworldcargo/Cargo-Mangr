<?php

namespace Modules\CustomerPortalApi\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;

/** Opt-in Customer mobile credentials for a privileged identity. Never a web principal. */
final class StagingCustomerCredential extends Model
{
    private const AUDIENCE = 'customer-profile';
    public const LINKED = 'customer-linked';
    private ?object $linkedDevice = null;

    public function linked(): bool
    {
        return (string) config('mobile_staging.linked_client_id') === (string) $this->client_id
            && (int) $this->client_id > 0;
    }

    public function device(): ?object
    {
        return $this->linkedDevice;
    }

    public static function forOperations(Request $request): ?self
    {
        $credential = self::fromToken($request);
        if (!$credential) return null;
        abort_unless($credential->device() && app(\Modules\CustomerPortalApi\Services\Portal\PortalBffService::class)
            ->isMobileRequest($request), 403);
        if (!$request->isMethod('GET')) {
            abort_unless(hash_equals(self::csrf($request->bearerToken()),
                (string) $request->header(config('customerportalapi.csrf_header', 'X-CSRF-Token'))), 419);
        }
        return $credential;
    }

    public $incrementing = false;
    protected $hidden = ['password'];

    public static function resolve(?User $owner): ?self
    {
        if (!app()->environment('staging') || !$owner || (int) $owner->role !== User::ADMIN
            || !$owner->verified || !$owner->email_verified_at) {
            return null;
        }
        $credential = self::find($owner->id);
        if (!$credential || strcasecmp($credential->email, $owner->email) !== 0) {
            return null;
        }
        $client = app(PortalCustomerAccess::class)->clientFor($owner);
        if (!$client || (int) $client->id !== (int) $credential->client_id
            || strcasecmp((string) $client->email, $credential->email) !== 0) {
            return null;
        }
        $credential->setRelation('client', $client);
        return $credential;
    }

    public function current(): bool
    {
        $fresh = self::resolve(User::find($this->id));
        return $fresh && $fresh->email === $this->email
            && (int) $fresh->client_id === (int) $this->client_id && $fresh->password === $this->password;
    }

    public function profile(): array
    {
        $names = preg_split('/\s+/', trim($this->client->name), 2);
        return ['id' => (string) $this->id, 'firstName' => $names[0], 'lastName' => $names[1] ?? '',
            'email' => $this->email, 'phone' => $this->client->responsible_mobile, 'avatar' => null,
            'provider' => 'password', 'verified' => true];
    }

    public function setCustomerPassword(string $password): void
    {
        DB::transaction(function () use ($password) {
            $locked = self::lockForUpdate()->findOrFail($this->id);
            abort_unless($this->current(), 409);
            $locked->password = Hash::make($password);
            $locked->saveOrFail();
            DB::table('staging_mobile_grants')->whereIn('role', [self::AUDIENCE, self::LINKED])
                ->where('user_id', $this->id)->delete();
        });
    }

    public function issue(): array
    {
        abort_unless($this->password && StagingOtp::customer($this), 401);
        $token = Str::random(96);
        StagingDeviceGrant::issue($this->linked() ? self::LINKED : self::AUDIENCE, $token, $this, null, $this->client_id);
        return ['token' => $token, 'csrfToken' => self::csrf($token), 'expiresAt' => null];
    }

    public static function fromToken(Request $request): ?self
    {
        if (!app()->environment('staging')) {
            return null;
        }
        $grant = StagingDeviceGrant::lookup(self::LINKED, (string) $request->bearerToken())
            ?? StagingDeviceGrant::lookup(self::AUDIENCE, (string) $request->bearerToken());
        if (!$grant) {
            return null;
        }
        $credential = self::resolve(User::find($grant->user_id));
        abort_unless($credential && $credential->password && StagingOtp::customer($credential)
            && (int) $grant->access_version === (int) $credential->client_id
            && StagingDeviceGrant::matches($grant, $credential), 401);
        if ($grant->role === self::LINKED) {
            abort_unless($credential->linked(), 401);
            $credential->linkedDevice = $grant;
        }
        return $credential;
    }

    public static function csrf(string $token): string
    {
        return hash_hmac('sha256', self::AUDIENCE.':'.$token, config('app.key'));
    }

    public static function logout(Request $request): void
    {
        StagingDeviceGrant::revoke(self::LINKED, (string) $request->bearerToken());
        StagingDeviceGrant::revoke(self::AUDIENCE, (string) $request->bearerToken());
    }
}
