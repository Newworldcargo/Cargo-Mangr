<?php

namespace Modules\Cargo\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\ClientAddress;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Staff;

/** A Cargo profile may only remove a login dedicated to that single profile. */
final class ProfileDeletionService
{
    public function __construct(private readonly ProfileIdentity $identity) {}

    private function validatedIds($ids): array
    {
        return validator(['ids' => $ids], [
            'ids' => 'required|array',
            'ids.*' => 'required|integer|min:1|distinct',
        ])->validate()['ids'];
    }

    /** Check the last decision for each user/app pair, including temporarily ineligible profiles. */
    private function requireRevoked($ids, ?string $app = null): void
    {
        if (!app()->environment('staging', 'testing')) {
            return;
        }
        $latest = DB::table('mobile_access_events')->selectRaw('MAX(id)')
            ->whereIn('user_id', $ids)->groupBy('user_id', 'app');
        if ($app) {
            $latest->where('app', $app);
        }
        if (DB::table('mobile_access_events')->whereIn('id', $latest)->where('granted', true)->exists()) {
            throw ValidationException::withMessages([
                'identity' => 'Revoke the linked mobile access in Users → App access before deleting.',
            ]);
        }
    }

    public function deleteStaff($ids): void
    {
        $ids = $this->validatedIds($ids);
        DB::transaction(function () use ($ids) {
            $staff = Staff::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($staff->count() === count($ids), 404);
            $userIds = $staff->pluck('user_id');
            User::whereKey($userIds)->orderBy('id')->lockForUpdate()->get();
            $this->requireRevoked($userIds, 'agent');
            Staff::destroy($ids);
        }, 3);
    }

    /** The Users screen manages internal logins. Operational profiles have separate lifecycles. */
    public function deleteInternalUsers($ids): void
    {
        $ids = $this->validatedIds($ids);
        DB::transaction(function () use ($ids) {
            $users = User::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($users->count() === count($ids), 404);
            $this->requireRevoked($ids);
            foreach ([Branch::class, Driver::class, Client::class] as $profile) {
                if ($profile::whereIn('user_id', $ids)->lockForUpdate()->first(['id'])) {
                    throw ValidationException::withMessages([
                        'identity' => 'A selected login has an operational profile. No users were deleted.',
                    ]);
                }
            }
            $users->each->delete();
        }, 3);
    }

    public function delete(string $model, $ids): void
    {
        if (!in_array($model, [Branch::class, Client::class, Driver::class], true)) {
            throw new \InvalidArgumentException('Unsupported profile');
        }
        $ids = $this->validatedIds($ids);
        DB::transaction(function () use ($model, $ids) {
            $profiles = $model::whereKey($ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless($profiles->count() === count($ids), 404);
            $userIds = $profiles->pluck('user_id')->filter()->unique();
            $users = User::whereKey($userIds)->orderBy('id')->lockForUpdate()->get();

            // Validate the entire selection before any model events or address deletion.
            abort_unless($users->count() === $userIds->count(), 409, 'The linked login is missing.');
            $this->requireRevoked($userIds);
            $this->identity->assertDedicated($model, $users);

            if ($model === Driver::class) {
                foreach (['shipments', 'missions'] as $table) {
                    if (DB::table($table)->whereIn('captain_id', $ids)->lockForUpdate()->first(['id'])) {
                        throw ValidationException::withMessages([
                            'identity' => 'A selected driver has shipment or mission history. No drivers were deleted.',
                        ]);
                    }
                }
            }

            if ($model === Client::class) {
                ClientAddress::whereIn('client_id', $ids)->get()->each->delete();
            }
            $users->each->delete();
            $model::destroy($ids);
        }, 3);
    }
}
