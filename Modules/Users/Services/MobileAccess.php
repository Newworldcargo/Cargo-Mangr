<?php

namespace Modules\Users\Services;

use App\Models\User;
use App\Support\MobileRelease;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Entities\Staff;
use Modules\Cargo\Services\BranchAccessService;

/** Each administrator decision supersedes the previous decision for just one app. */
final class MobileAccess
{
    public function __construct(private BranchAccessService $branches, private ImpersonationService $impersonation)
    {
    }

    public function authorize(User $actor): void
    {
        abort_unless(MobileRelease::accessAdmin(), 404);
        abort_unless($this->branches->isTopAdmin($actor) && !$this->impersonation->isActive(), 403);
    }

    public function latest(int $id, string $app): ?object
    {
        return DB::table('mobile_access_events')->where('user_id', $id)->where('app', $app)
            ->orderByDesc('id')->first();
    }

    public function branchesFor(User $user, string $app)
    {
        $branches = Branch::where('is_archived', 0);
        if ($app === 'agent') {
            $branches->whereIn('id', $this->branches->branchIdsFor($user));
        } elseif (Driver::where('user_id', $user->id)->exists()) {
            $branches->whereIn('id', Driver::where('user_id', $user->id)->select('branch_id'));
        }
        return $branches->orderBy('name')->get(['id', 'name']);
    }

    public function eligibleStaffAgent(User $user, int $branch): bool
    {
        return $this->profile($user, 'agent', $branch) !== null;
    }

    private function profile(User $user, string $app, int $branch): ?int
    {
        if (!$user->verified || !Branch::whereKey($branch)->where('is_archived', 0)->exists()) {
            return null;
        }
        if ($app === 'agent') {
            if (!in_array((int) $user->role, [0, 2], true) || !$this->branches->canAccessBranch($user, $branch)) {
                return null;
            }
            $query = Staff::where('user_id', $user->id);
        } else {
            if (!in_array((int) $user->role, [0, User::ADMIN, 2, 4, 5, User::MOBILE_APPLICANT], true)) {
                return null;
            }
            $query = Driver::where('user_id', $user->id);
        }
        $profiles = $query->where('is_archived', 0)->limit(2)->get(['id', 'branch_id']);
        if ($profiles->count() !== 1) {
            return null;
        }
        $profile = $profiles->first();
        if ($app === 'driver' && (int) $profile->branch_id !== $branch) {
            return null;
        }
        return (int) $profile->id;
    }

    /** Null denies access. Zero identifies the original staging fixture policy. */
    public function version(?User $user, string $app): ?int
    {
        if (!MobileRelease::accessAdmin() || !$user || !$user->verified
            || !in_array($app, ['agent', 'driver'], true)) {
            return null;
        }
        // Password-only operator clients cannot satisfy a privileged or MFA login.
        if (app()->environment('production') && ((int) $user->role === User::ADMIN || $user->two_factor_secret)) {
            return null;
        }
        $event = $this->latest($user->id, $app);
        if ($event) {
            // A promotion must never activate an earlier grant for a privileged login.
            if ((bool) $event->admin_confirmed !== ((int) $user->role === User::ADMIN)) {
                return null;
            }
            if ($app === 'agent' && isset($event->partner_organization)) {
                return $event->granted && in_array((int) $user->role, [0, User::ADMIN, 2, 4, 5, User::MOBILE_APPLICANT], true)
                    && Branch::whereKey($event->branch_id)->where('is_archived', 0)->exists()
                    ? (int) $event->id : null;
            }
            return $event->granted && $this->profile($user, $app, (int) $event->branch_id) === (int) $event->profile_id
                ? (int) $event->id : null;
        }
        if (app()->environment('production')) return null;
        if (!in_array((int) $user->role, [2, 4, 5], true)
            || !in_array((string) $user->id, config('mobile_staging.'.$app, []), true)) {
            return null;
        }
        return $app === 'agent' || ((int) $user->role === 5 && Driver::where('user_id', $user->id)
            ->where('is_archived', 0)->exists()) ? 0 : null;
    }

    public function decide(User $actor, int $target, string $app, array $input, bool $reviewed = false, bool $shipmentTeam = false): void
    {
        if (!$shipmentTeam) {
            $this->authorize($actor);
        }
        abort_if(((int) $actor->id === $target) || !in_array($app, ['agent', 'driver'], true), 403);
        $data = validator($input, [
            'action' => 'required|in:grant,revoke',
            'version' => 'required|integer|min:0',
            'branch_id' => 'required_if:action,grant|nullable|integer|min:1',
            'reason' => 'required|string|max:255',
            'partner_organization' => 'nullable|string|max:120',
        ])->validate();

        DB::transaction(function () use ($actor, $target, $app, $data, $input, $reviewed, $shipmentTeam) {
            $user = User::lockForUpdate()->findOrFail($target);
            $previous = $this->latest($target, $app);
            abort_if((int) $data['version'] !== (int) ($previous->id ?? 0), 409, 'Access changed. Refresh and retry.');
            $grant = $data['action'] === 'grant';
            $admin = (int) $user->role === User::ADMIN;
            if ($shipmentTeam) {
                validator($input, ['confirm_link' => 'accepted', 'identity_email' => 'required|string'])->validate();
                abort_unless($user->email === $input['identity_email'], 409, 'Login changed. Look it up again.');
                $status = $grant ? 'approved' : ($input['team_status'] ?? 'suspended');
                abort_unless(in_array($status, ['approved', 'suspended', 'deactivated'], true), 422);
                $operation = $grant ? 'approve' : ($status === 'suspended' ? 'suspend' : 'delete');
                $scope = (int) ($grant ? $data['branch_id'] : ($previous->branch_id ?? $data['branch_id'] ?? 0));
                app(ShipmentTeam::class)->check($actor, $app, $operation, $scope, $user);
                if ($grant && ($previous->granted ?? false)) {
                    abort_unless($app === 'agent' && !empty($input['amend']) && $previous->partner_organization
                        && (int) $previous->branch_id === $scope, 409);
                    if (DB::table('mobile_assignments')->where('agent_grant', $previous->id)->whereNotNull('active_shipment')->exists()) {
                        throw ValidationException::withMessages(['access' => 'Finish active assignments before changing the partnership.']);
                    }
                }
                if (!$grant) {
                    abort_unless(($previous->granted ?? false) || ($app === 'driver' && !isset($previous->team_status))
                        || ($status === 'deactivated' && ($previous->team_status ?? null) === 'suspended'), 409);
                }
                if ($admin) {
                    validator($input, ['current_password' => 'required|string|current_password:web'])->validate();
                }
            } elseif (isset($previous->team_status) || DB::table('shipment_team_requests')
                ->where('user_id', $target)->where('app', $app)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['access' => 'Manage this membership in Shipment Team.']);
            } elseif ($grant && $admin) {
                throw ValidationException::withMessages(['access' => 'Confirm this administrator in Shipment Team.']);
            }
            if ($grant && (!$user->verified || !in_array((int) $user->role, [0, User::ADMIN, 2, 4, 5, User::MOBILE_APPLICANT], true))) {
                throw ValidationException::withMessages(['access' => 'An eligible verified login is required.']);
            }
            $branch = $previous->branch_id ?? null;
            $profile = $previous->profile_id ?? null;
            $partner = $data['partner_organization'] ?? null;
            if ($shipmentTeam && $app === 'driver') {
                $driver = Driver::where('user_id', $target)->lockForUpdate()->first();
                if (!$grant || $driver) {
                    abort_unless($driver && (int) $driver->branch_id === $scope, 409);
                    if ($driver->is_archived) {
                        abort_unless(in_array($previous->team_status ?? null, ['suspended','deactivated'], true)
                            && (int) $previous->profile_id === $driver->id, 409);
                    }
                    $driver->update(['is_archived' => !$grant]);
                    $profile = $driver->id;
                    $branch = $scope;
                }
            }
            if ($grant && $partner !== null) {
                validator($input, ['confirm_link' => 'accepted'])->validate();
                abort_unless($app === 'agent' && !empty(trim($partner)), 422);
                $branch = (int) $data['branch_id'];
                Branch::where('is_archived', 0)->lockForUpdate()->findOrFail($branch);
                $profile = null;
            } elseif ($grant) {
                $branch = (int) $data['branch_id'];
                if ($app === 'driver' && !Driver::where('user_id', $target)->exists()) {
                    $details = validator($input, [
                        'confirm_link' => 'accepted',
                        'responsible_mobile' => 'required|string|min:5|max:30',
                        'country_code' => 'required|string|max:8',
                        'national_id' => 'required|string|max:100',
                        'responsible_name' => 'required|string|max:100',
                    ])->validate();
                    ApplicantPhone::validateOwner($details);
                    unset($details['confirm_link']);
                    Branch::where('is_archived', 0)->lockForUpdate()->findOrFail($branch);
                    $driver = Driver::create($details + [
                        'name' => $user->name, 'email' => $user->email, 'user_id' => $target,
                        'branch_id' => $branch, 'code' => 0, 'created_by' => $actor->id,
                    ]);
                    $driver->update(['code' => $driver->id]);
                }
                $profile = $this->profile($user, $app, $branch);
                if (!$profile) {
                    throw ValidationException::withMessages(['access' => 'Check verification, user type, active profile and branch assignment.']);
                }
            }
            DB::table('mobile_access_events')->insert([
                'user_id' => $target, 'app' => $app, 'granted' => $grant,
                'team_status' => $status ?? null,
                'engagement' => !$grant ? null : ($app === 'agent'
                    ? ($partner !== null ? 'external' : 'internal')
                    : ($shipmentTeam && ($input['engagement'] ?? null) === 'internal' ? 'internal' : 'external')),
                'admin_confirmed' => $grant && $admin,
                'partner_organization' => $grant ? $partner : ($shipmentTeam ? ($previous->partner_organization ?? null) : null),
                'profile_id' => $profile, 'branch_id' => $branch, 'actor_id' => $actor->id,
                'reason' => $data['reason'], 'created_at' => now(),
            ]);
            if ($grant && app()->environment('staging', 'testing')) {
                MobileApplications::granted($target, $app, $actor->id, $reviewed);
            }
        }, 3);
    }
}
