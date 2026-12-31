<?php

namespace Modules\Cargo\Services\Mobile;

use App\Models\User;
use App\Support\MobileRelease;
use Modules\Users\Services\OperatorSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\CustomerPortalApi\Services\Portal\StagingDeviceGrant;
use Modules\Users\Services\MobileAccess;

/** A single app grant, never a web guard or a primary-role shortcut. */
final class Operator
{
    private function __construct(public readonly User $user, public readonly object $grant, public readonly ?string $deviceHash = null)
    {
    }

    public static function session(Request $request, string $role): self
    {
        if (app()->environment('production')) {
            abort_unless(MobileRelease::operatorReads() && $request->isMethod('GET')
                && in_array($request->path(), array_map(fn ($path) => "api/v1/mobile/$role/$path",
                    ['dashboard','assignments','activity','wallet']), true), 404);
            $device = OperatorSessions::lookup($role, (string) $request->bearerToken());
        } else {
            abort_unless(StagingDeviceGrant::enabled(), 404);
            $device = StagingDeviceGrant::lookup($role, (string) $request->bearerToken(), DB::transactionLevel() > 0);
        }
        abort_unless($device && (int) $device->access_version > 0, 401);
        $operator = self::resolveGrant($device->user_id, $role);
        abort_unless((int) $operator->grant->id === (int) $device->access_version
            && StagingDeviceGrant::matches($device, $operator->user), 401);
        return new self($operator->user, $operator->grant, $device->device_hash);
    }

    public static function current(int $id, string $role): self
    {
        abort_unless(StagingDeviceGrant::enabled() && in_array($role, ['agent', 'driver'], true), 404);
        return self::resolveGrant($id, $role);
    }

    private static function resolveGrant(int $id, string $role): self
    {
        $user = User::whereKey($id)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        $access = app(MobileAccess::class);
        $version = $access->version($user, $role);
        abort_unless($version, 403);
        $grant = $access->latest($id, $role);
        abort_unless($grant && (int) $grant->id === $version, 403);
        return new self($user, $grant);
    }

    public function availability(): array
    {
        $row = DB::table('mobile_availability')->where('grant_id', $this->grant->id)->first();
        $eligible = $row && $row->available && (new OperatorWallet($this))->summary()['eligible'];
        return ['available' => $eligible, 'revision' => (int) ($row->revision ?? 0),
            'updatedAt' => $row ? \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String() : null];
    }

    /** Must be called under the identity lock. */
    public function setAvailability(bool $available, int $revision, array $confirmation = []): array
    {
        $old = $this->availability();
        if ($old['revision'] === $revision + 1 && $old['available'] === $available) return $old;
        abort_unless($old['revision'] === $revision, 409, 'Refresh availability.');
        if ($available) (new OperatorWallet($this))->online($confirmation);
        DB::table('mobile_availability')->updateOrInsert(['grant_id' => $this->grant->id],
            ['available' => $available, 'relayed_at' => null, 'revision' => $revision + 1, 'updated_at' => now()]);
        return $this->availability();
    }
}
