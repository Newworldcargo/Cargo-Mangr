<?php

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\CustomerPortalApi\Services\Portal\PortalAccountIdentifier;
use Modules\Users\Services\ApplicantPhone;
use Modules\Users\Services\ApplicantEmail;
use Modules\CustomerPortalApi\Services\Portal\StagingOtp;
use Modules\Users\Services\MobileAccess;
use Modules\Users\Services\MobileApplications;

final class MobileApplicationController
{
    public function __construct()
    {
        abort_unless(app()->environment('staging', 'testing'), 404);
        abort_if(app()->environment('staging') && in_array(config('cache.default'), ['null', 'array'], true), 503);
    }

    private function eligible(?User $user): bool
    {
        if (!$user || !$user->verified || !in_array((int) $user->role, [0, 2, 4, 5, User::MOBILE_APPLICANT], true)) {
            return false;
        }
        // A staging database may include a production snapshot. Only explicitly
        // enrolled identities and staging-created applicants may start onboarding.
        return !app()->environment('staging') || StagingOtp::approved($user)
            || (int) $user->role === User::MOBILE_APPLICANT;
    }

    private function key(string $role, string $token): string
    {
        return 'mobile-application:'.$role.':'.hash('sha256', $token);
    }

    private function issue(User $user, string $role)
    {
        $token = Str::random(64);
        abort_unless(Cache::put($this->key($role, $token), [
            'id' => $user->id, 'binding' => hash('sha256', $user->password),
        ], 1800), 503);
        return response()->json(['data' => ['application_token' => $token, 'expires_in' => 1800]])
            ->header('Cache-Control', 'no-store');
    }

    public function session(Request $request, string $role, PortalAccountIdentifier $accounts)
    {
        $data = $request->validate(['identifier' => 'required|string|max:255', 'password' => 'required|string|max:512']);
        $user = $accounts->find($data['identifier']);
        abort_unless($this->eligible($user) && Hash::check($data['password'], $user->password), 401);
        return $this->issue($user, $role);
    }

    public function register(Request $request, string $role)
    {
        $data = $request->validate([
            'email' => 'required|email|max:255', 'name' => 'required|string|max:100',
            'password' => 'required|string|min:12|max:72', 'invite' => 'required|string|size:64',
        ]);
        $email = strtolower($data['email']);
        $invites = config('mobile_staging.application_invites', []);
        $digest = hash('sha256', $data['invite']);
        abort_unless(str_ends_with($email, '@staging.example.test')
            && hash_equals((string) ($invites[$role][$email] ?? ''), $digest), 403);
        $user = DB::transaction(function () use ($data, $email, $digest) {
            abort_unless(DB::table('mobile_invite_uses')->insertOrIgnore([
                'digest' => $digest, 'created_at' => now(),
            ]), 409);
            abort_if(User::whereRaw('LOWER(email) = ?', [$email])->exists(), 409);
            return User::create(['name' => $data['name'], 'email' => $email, 'role' => User::MOBILE_APPLICANT,
                'verified' => true, 'password' => Hash::make($data['password'])]);
        });
        return $this->issue($user, $role);
    }

    private function applicant(array $session, bool $lock): User
    {
        $user = User::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($session['id']);
        abort_unless($this->eligible($user) && hash_equals($session['binding'], hash('sha256', $user->password)), 401);
        return $user;
    }

    public function email(Request $request, string $role, string $step, ApplicantEmail $emails)
    {
        $key = $this->key($role, (string) $request->bearerToken());
        $session = Cache::get($key);
        abort_unless($session, 401);
        $user = $this->applicant($session, false);
        $data = $request->validate(['code' => $step === 'check' ? 'required|string|digits:6' : 'prohibited']);
        $emails->challenge($user, $key, $step === 'check' ? $data['code'] : null);
        return response()->noContent();
    }

    public function phone(Request $request, string $role, string $step, ApplicantPhone $phones)
    {
        $key = $this->key($role, (string) $request->bearerToken());
        $session = Cache::get($key);
        abort_unless($session, 401);
        $user = $this->applicant($session, false);
        $data = $request->validate([
            'phone' => ['required', 'string', ApplicantPhone::RULE],
            'code' => $step === 'check' ? 'required|string|regex:/^[0-9]{4,10}$/D' : 'prohibited',
        ]);
        $phones->challenge($user->id, $key, $data['phone'], $step === 'check' ? $data['code'] : null);
        return response()->noContent();
    }

    public function application(Request $request, string $role, MobileApplications $applications, MobileAccess $access)
    {
        $key = $this->key($role, (string) $request->bearerToken());
        $session = Cache::get($key);
        abort_unless($session, 401);
        $documents = $request->routeIs('mobile.application.documents');
        if (!$documents && $request->isMethod('delete')) {
            Cache::forget($key);
            return response()->noContent();
        }
        return DB::transaction(function () use ($request, $role, $session, $applications, $access, $documents, $key) {
            $user = $this->applicant($session, true);
            $active = $access->version($user, $role) !== null;
            if ($documents) {
                abort_if($active, 409);
                $row = $applications->document($user, $role, $request->all(), $request->isMethod('delete'));
            } elseif ($request->isMethod('put')) {
                abort_if($active, 409);
                $row = $applications->update($user, $role, $request->all(), $key);
            } else {
                $row = MobileApplications::find($user->id, $role);
            }
            return response()->json(['data' => [
                'documents' => $row ? MobileApplications::documents($row->id) : [],
                'verification_channels' => array_values(array_filter([
                    StagingOtp::approved($user) ? 'email' : null,
                    ApplicantPhone::available($user->id) ? 'sms' : null,
                ])),
                'email_confirmed' => ApplicantEmail::verified($user, $key)
                    || hash_equals(ApplicantEmail::binding($user), (string) ($row->email_binding ?? '')),
                'phone_verified' => !empty($row->phone_verified_at),
                'app' => $role, 'active' => $active, 'status' => $row->status ?? 'new',
                'version' => $row->version ?? 0, 'feedback' => $row->feedback ?? null,
                'kind' => $row->kind ?? null, 'details' => $row ? MobileApplications::details($row) : null,
            ]])->header('Cache-Control', 'no-store');
        });
    }
}
