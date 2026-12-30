<?php

namespace Modules\Cargo\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Client;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Staff;

final class ProfileIdentity
{
    // Both staff codes exist in historical installations.
    private const ROLES = [
        Staff::class => [User::STAFF, 2],
        Branch::class => [3],
        Client::class => [4],
        Driver::class => [5],
    ];

    /** The caller locks the users first. Include archived profiles and repeated links. */
    public function assertDedicated(string $profile, Collection $users): void
    {
        $roles = self::ROLES[$profile] ?? throw new \InvalidArgumentException('Unsupported profile');
        $ids = $users->pluck('id');
        if ($users->contains(fn (User $user) => !in_array((int) $user->role, $roles, true))) {
            $this->reject();
        }
        foreach (array_keys(self::ROLES) as $type) {
            $links = $type::whereIn('user_id', $ids)->orderBy('id')->lockForUpdate()->pluck('user_id');
            if ($type === $profile) {
                if ($links->count() !== $ids->count() || $links->unique()->count() !== $ids->count()) {
                    $this->reject();
                }
            } elseif ($links->isNotEmpty()) {
                $this->reject();
            }
        }
    }

    private function reject(): void
    {
        throw ValidationException::withMessages([
            'identity' => 'This login is not dedicated to this profile. Manage the login separately.',
        ]);
    }
}
