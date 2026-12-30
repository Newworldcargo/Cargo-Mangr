<?php

namespace Modules\Users\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Modules\Cargo\Entities\Branch;
use Modules\Cargo\Entities\Driver;
use Modules\Cargo\Services\BranchAccessService;

final class ShipmentTeam
{
    public function __construct(private BranchAccessService $branches, private ImpersonationService $impersonation) {}

    /** Only restrict legacy driver-only sessions. Shared customer and admin roles remain independent. */
    public static function suspendedDriver(User $user): bool
    {
        if ((int) $user->role !== 5 || !app()->environment('staging', 'testing')) {
            return false;
        }
        $event = app(MobileAccess::class)->latest($user->id, 'driver');
        return in_array($event->team_status ?? null, ['suspended', 'deactivated'], true);
    }

    public function allows(User $actor, string $app, string $action): bool
    {
        if (!app()->environment('staging', 'testing') || $this->impersonation->isActive()) {
            return false;
        }
        $group = $app === 'driver' ? 'drivers' : 'partners';
        return $this->branches->isTopAdmin($actor) || (in_array((int) $actor->role, [0, 2, 3], true)
            && $actor->can('manage-'.$group) && $actor->can($action.'-'.$group));
    }

    public function check(User $actor, string $app, string $action, int $branch, ?User $target = null): void
    {
        abort_unless($this->allows($actor, $app, $action) && $this->branches->canAccessBranch($actor, $branch), 403);
        if ($target && (int) $target->role === User::ADMIN) {
            abort_unless($this->branches->isTopAdmin($actor), 403);
        }
        Branch::whereKey($branch)->where('is_archived', 0)->firstOrFail();
    }

    public function branches(User $actor)
    {
        return Branch::whereIn('id', $this->branches->branchIdsFor($actor))->where('is_archived', 0)->orderBy('name')->get(['id','name']);
    }

    public static function lookup(string $email): ?User
    {
        $matches = User::whereRaw('LOWER(email) = ?', [mb_strtolower(trim($email))])->limit(2)->get();
        if ($matches->count() > 1) {
            throw ValidationException::withMessages(['email' => 'Multiple logins match. Resolve the duplicate before continuing.']);
        }
        return $matches->first();
    }

    public function submit(Request $request, string $app, ?User $target): void
    {
        $actor = $request->user();
        $data = $request->validate([
            'email' => 'required|email|max:255', 'branch_id' => 'required|integer',
            'reason' => 'required|string|max:255', 'confirm_link' => 'accepted',
        ]);
        $branch = (int) $data['branch_id'];
        $amend = $request->input('action') === 'amend';
        $this->check($actor, $app, $amend ? 'edit' : 'create', $branch, $target);
        $email = mb_strtolower($data['email']);
        $match = self::lookup($email);
        abort_unless($match?->id === $target?->id, 409, 'Login changed. Look it up again.');
        $request->validate(['engagement'=>'sometimes|in:internal,external']);
        $details = ['role' => $target?->role, 'engagement' => $amend ? 'external' : $request->input('engagement','external')];
        if (!$target) {
            $new = $request->validate(['name' => 'required|string|max:100', 'password' => 'required|string|min:8|max:72|confirmed']);
            $details['hash'] = Hash::make($new['password']);
        } elseif (!$target->verified || (int) $target->role === 3) {
            throw ValidationException::withMessages(['email' => 'Use a verified individual login.']);
        }
        $last = $target ? app(MobileAccess::class)->latest($target->id, $app) : null;
        if ($amend) {
            abort_unless($app === 'agent' && ($last->granted ?? false) && $last->partner_organization
                && $last->branch_id == $branch && $last->id == $request->input('version'), 409);
            $details['amend'] = true;
        } else {
            abort_if($last && $last->granted, 409, 'This login already has access.');
        }
        $details['version'] = $last->id ?? 0;
        if ($app === 'agent') {
            if ($details['engagement'] === 'internal') {
                $this->requireStaffAgent($target, $branch);
            } else {
                $details += $request->validate(['partner_organization' => 'required|string|max:120']);
            }
        } else {
            $driver = $target ? Driver::where('user_id', $target->id)->first() : null;
            if ($driver) {
                abort_unless((int) $driver->branch_id === $branch, 403);
                $details['driver_id'] = $driver->id;
            } else {
                $details += $request->validate([
                    'national_id' => 'required|string|max:100', 'country_code' => 'required|string|max:8',
                    'responsible_mobile' => 'required|string|max:30', 'responsible_name' => 'required|string|max:100',
                    'image' => 'nullable|image|mimes:jpeg,png,webp,gif|max:2048',
                ]);
                if (str_starts_with($details['responsible_mobile'], '+')) {
                    $dial = '+'.ltrim($details['country_code'], '+');
                    if (str_starts_with($details['responsible_mobile'], $dial)) {
                        $details['responsible_mobile'] = substr($details['responsible_mobile'], strlen($dial));
                    }
                }
                ApplicantPhone::validateOwner($details);
                if ($file = $request->file('image')) {
                    $details['image'] = base64_encode($file->get());
                    $details['extension'] = $file->extension();
                }
            }
        }
        $key = hash('sha256', $app.':'.$email);
        $inserted = DB::table('shipment_team_requests')->insertOrIgnore([
            'app' => $app, 'user_id' => $target?->id, 'email' => $email, 'name' => $target?->name ?? $new['name'],
            'branch_id' => $branch, 'requested_by' => $actor->id, 'reason' => $data['reason'],
            'pending_key' => $key, 'payload' => Crypt::encrypt($details), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (!$inserted) {
            throw ValidationException::withMessages(['email' => 'A request is already pending for this login.']);
        }
    }

    private function requireStaffAgent(?User $user, int $branch): void
    {
        if (!$user || !app(MobileAccess::class)->eligibleStaffAgent($user, $branch)) {
            throw ValidationException::withMessages(['engagement'=>'Internal agents need an active staff profile with access to the selected branch.']);
        }
    }

    public function review(Request $request, string $app, string $action): void
    {
        $actor = $request->user();
        $data = $request->validate(['revision' => 'required|integer', 'request_id' => 'required|integer', 'reason' => 'required|string|max:255']);
        DB::transaction(function () use ($data, $app, $actor, $action, $request) {
            $row = DB::table('shipment_team_requests')->where('app', $app)->lockForUpdate()->find($data['request_id']);
            abort_unless($row && $row->status === 'pending' && $row->revision == $data['revision'], 409);
            $user = $row->user_id ? User::lockForUpdate()->find($row->user_id) : null;
            $this->check($actor, $app, match ($action) {
                'cancel' => 'delete', 'edit' => 'edit', default => 'approve',
            }, $row->branch_id, $user);
            $details = Crypt::decrypt($row->payload);
            abort_if((int) $details['role'] === User::ADMIN && (int) $actor->role !== User::ADMIN, 403);
            if ($action === 'edit') {
                $branch = (int) $request->validate(['branch_id' => 'required|integer'])['branch_id'];
                $this->check($actor, $app, 'edit', $branch, $user);
                abort_if(($branch != $row->branch_id) && (isset($details['driver_id']) || isset($details['amend'])), 409);
                if ($app === 'agent' && ($details['engagement'] ?? null) === 'internal') {
                    $this->requireStaffAgent($user, $branch);
                } elseif ($app === 'agent') {
                    $details['partner_organization'] = $request->validate(['partner_organization' => 'required|string|max:120'])['partner_organization'];
                }
                DB::table('shipment_team_requests')->where('id', $row->id)->update([
                    'payload' => Crypt::encrypt($details), 'branch_id' => $branch, 'reason' => $data['reason'],
                    'edited_by' => $actor->id, 'revision' => $row->revision + 1, 'updated_at' => now(),
                ]);
                return;
            }
            if ($action !== 'cancel') {
                abort_if(in_array($actor->id, [$row->requested_by, $row->edited_by, $row->user_id]), 403);
            }
            if ($action === 'approve') {
                abort_unless(self::lookup($row->email)?->id == $row->user_id && $user?->role === $details['role'], 409);
                if (!$user) {
                    abort_if($row->user_id || empty($details['hash']), 409);
                    $user = User::create(['name' => $row->name, 'email' => $row->email, 'verified' => true,
                        'role' => $app === 'driver' ? 5 : User::MOBILE_APPLICANT, 'password' => $details['hash']]);
                }
                if ($app === 'driver') {
                    abort_unless(Driver::where('user_id', $user->id)->value('id') == ($details['driver_id'] ?? null), 409);
                }
                app(MobileAccess::class)->decide($actor, $user->id, $app, [
                    'branch_id' => $row->branch_id, 'action' => 'grant','reason' => $data['reason'],
                    'confirm_link' => true, 'identity_email' => $user->email, 'current_password' => $request->input('current_password'),
                ] + $details, false, true);
                if ($app === 'driver' && !isset($details['driver_id'])) {
                    $driver = Driver::where('user_id', $user->id)->firstOrFail();
                    if (isset($details['image'])) {
                        $path = 'avatars/'.\Illuminate\Support\Str::uuid().'.'.$details['extension'];
                        abort_unless(\Illuminate\Support\Facades\Storage::disk('public')->put($path, base64_decode($details['image'])), 500);
                        $driver->update(['avatar' => $path]);
                    }
                    event(new \Modules\Cargo\Events\AddDriver($driver));
                }
            }
            DB::table('shipment_team_requests')->where('id', $row->id)->update([
                'status' => match ($action) { 'approve' => 'approved', 'reject' => 'rejected', 'cancel' => 'cancelled' },
                'pending_key' => null, 'payload' => null, 'reviewed_by' => $actor->id, 'decision' => $data['reason'],
                'user_id' => $user?->id ?? $row->user_id, 'updated_at' => now(),
            ]);
        }, 3);
    }
}
