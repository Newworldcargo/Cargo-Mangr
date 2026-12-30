<?php

namespace Modules\CustomerPortalApi\Http\Controllers\Api\V1;

use App\Models\User;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\Cargo\Entities\Client;
use Modules\CustomerPortalApi\Http\Resources\AuthUserResource;
use Modules\CustomerPortalApi\Services\Portal\GoogleIdentity;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;
use Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess;
use Modules\CustomerPortalApi\Services\Portal\PortalAccountIdentifier;
use Modules\CustomerPortalApi\Services\Portal\PortalOtpNotifier;

class AuthController extends PortalController
{
    public function csrf(Request $request)
    {
        if (!$request->session()->token()) {
            $request->session()->regenerateToken();
        }

        return $this->success($request, null);
    }

    public function googleChallenge(Request $request)
    {
        $clientId = (string) config('customerportalapi.google_web_client_id');
        if ($clientId === '') {
            return $this->problem($request, 'GOOGLE_UNAVAILABLE', 'Google sign-in is currently unavailable.', 503);
        }

        $nonce = Str::random(64);
        $request->session()->put('portal.google.challenge', ['nonce' => $nonce, 'expires' => time() + 600]);

        return $this->success($request, ['clientId' => $clientId, 'nonce' => $nonce])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    public function googleLogin(Request $request, GoogleIdentity $identity, PortalCustomerAccess $access)
    {
        $clientId = (string) config('customerportalapi.google_web_client_id');
        $credential = $request->input('credential');
        $challenge = $request->session()->get('portal.google.challenge');
        if ($clientId === '' || !is_string($credential) || strlen($credential) > 8192
            || !is_array($challenge) || $challenge['expires'] <= time()) {
            return $this->problem($request, 'GOOGLE_CHALLENGE_EXPIRED', 'Restart Google sign-in and try again.', 401);
        }

        try {
            $claims = $identity->verify($credential, $challenge['nonce'], $clientId);
        } catch (\UnexpectedValueException $error) {
            return $this->problem($request, 'GOOGLE_CREDENTIAL_REJECTED', 'Google sign-in could not be verified. Please try again.', 401);
        } catch (\RuntimeException $error) {
            return $this->problem($request, 'GOOGLE_UNAVAILABLE', 'Google sign-in is temporarily unavailable. Try again or use your password.', 503, [], true);
        }

        $request->session()->forget('portal.google.challenge');
        if (!Cache::add('portal.google.used.'.hash('sha256', $challenge['nonce']), true, 600)) {
            return $this->problem($request, 'GOOGLE_CHALLENGE_EXPIRED', 'Restart Google sign-in and try again.', 401);
        }

        $email = strtolower($claims['email']);
        $domain = substr(strrchr($email, '@'), 1);
        $googleOwnsEmail = $domain === 'gmail.com'
            || (is_string($claims['hd'] ?? null) && strcasecmp($claims['hd'], $domain) === 0);
        if (!$googleOwnsEmail) {
            return $this->problem($request, 'GOOGLE_PASSWORD_REQUIRED', 'Use your password to sign in with this email address.', 403);
        }

        $account = DB::transaction(function () use ($email, $claims, $access) {
            $matches = User::whereRaw('LOWER(email) = ?', [$email])->limit(2)->lockForUpdate()->get();
            $user = $matches->count() === 1 ? $matches->first() : null;
            if (!$user || (int) $user->role !== 4
                || ($user->provider && $user->provider !== 'google' && $user->provider !== 'password')
                || ($user->provider_id && $user->provider_id !== $claims['sub'])) {
                return null;
            }
            $client = $access->clientFor($user);
            if (!$client || User::where('provider', 'google')->where('provider_id', $claims['sub'])->where('id', '!=', $user->id)->exists()) {
                return null;
            }
            $user->provider = 'google';
            $user->provider_id = $claims['sub'];
            if ($user->isDirty()) $user->save();
            return [$user, $client];
        });

        if (!$account) {
            return $this->problem($request, 'GOOGLE_CUSTOMER_REQUIRED', 'No customer account is available for this Google email. Try another Google account or use your password.', 403);
        }

        [$user, $client] = $account;
        return $this->startCustomerSession($request, $user, $client, true);
    }

    private function stagingCustomer($user): bool
    {
        return \Modules\CustomerPortalApi\Services\Portal\StagingOtp::customer($user);
    }

    private function customerLogin(Request $request, string $identifier): User|StagingCustomerCredential|null
    {
        $user = app(PortalAccountIdentifier::class)->find($identifier);
        if (!app()->environment('staging') || !$user) {
            return $user;
        }
        if ((int) $user->role === User::ADMIN && app(PortalBffService::class)->isMobileRequest($request)) {
            $credential = StagingCustomerCredential::resolve($user);
            return $credential && $this->stagingCustomer($credential) ? $credential : null;
        }
        return $this->stagingCustomer($user) ? $user : null;
    }

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, $validator->errors()->toArray());
        }

        $identifier = trim($request->input('identifier'));
        $user = $this->customerLogin($request, $identifier);

        if (!$user || !$user->password || !Hash::check($request->input('password'), $user->password)) {
            return $this->problem($request, 'UNAUTHENTICATED', 'The supplied credentials are invalid.', 401);
        }

        if ($user instanceof StagingCustomerCredential) {
            return $this->success($request, $user->profile(), 200, ['mobileSession' => $user->issue()])
                ->header('Cache-Control', 'no-store');
        }

        // Only disclose email completion after the caller proves their credentials.
        if (app(\Modules\CustomerPortalApi\Services\Portal\PortalEmailRequirement::class)->needsRecovery($user)) {
            return $this->problem($request, 'EMAIL_REQUIRED', 'Add an email you can access to recover your customer account.', 403);
        }

        $client = app(\Modules\CustomerPortalApi\Services\Portal\PortalCustomerAccess::class)->clientFor($user);
        if (!$client) {
            return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);
        }

        return $this->startCustomerSession($request, $user, $client);
    }

    private function startCustomerSession(Request $request, User $user, Client $client, bool $googleVerified = false)
    {
        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $user->setRelation('portalClient', $client);
        $request->session()->forget('portal.google_verified_customer');
        if ($googleVerified) {
            // Trust Google for this sign-in without unlocking older password sessions.
            $request->session()->put('portal.google_verified_customer', (string) $user->id);
            $request->attributes->set('portal_google_verified', true);
        }

        return $this->withClientSession($request, (new AuthUserResource($user))->resolve($request), $user);
    }

    public function register(Request $request)
    {
        if (app()->environment('staging')) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Use the provisioned staging customer.', 422);
        }
        $validator = Validator::make($request->all(), [
            'firstName' => ['required', 'string', 'min:2', 'max:80'],
            'lastName' => ['nullable', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the highlighted fields.', 422, $validator->errors()->toArray());
        }

        $phone = \Modules\CustomerPortalApi\Services\Portal\RegistrationPhone::normalise($request->input('phone'));
        if (!$phone) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Enter a valid phone number with its country code.', 422,
                ['phone' => ['Enter a valid phone number with its country code.']]);
        }
        try {
        $user = \Illuminate\Support\Facades\Cache::lock('portal-register-phone:' . hash('sha256', $phone), 30)->block(5, function () use ($request, $phone) {
            if (app(\Modules\CustomerPortalApi\Services\Portal\RegistrationPhone::class)->exists($phone)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => 'This phone number is already registered. Sign in or recover your existing account.',
                ]);
            }
            return DB::transaction(function () use ($request) {
            $name = trim($request->input('firstName') . ' ' . $request->input('lastName', ''));
            $user = new User();
            $user->name = $name;
            $user->email = strtolower(trim($request->input('email')));
            $user->password = Hash::make($request->input('password'));
            $user->responsible_mobile = trim($request->input('phone'));
            $user->role = 4;
            $user->verified = false;
            $user->otp = random_int(100000, 999999);
            $user->otp_expires_at = now()->addMinutes(10);
            $user->save();

            $client = new Client();
            $client->code = 0;
            $client->user_id = $user->id;
            $client->name = $name;
            $client->email = $user->email;
            $client->responsible_name = $name;
            $client->responsible_mobile = $user->responsible_mobile;
            $client->is_archived = 0;
            $client->created_by = $user->id;
            $client->save();
            $client->code = $client->id;
            $client->save();

            return $user->fresh();
            });
        });
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return $this->problem($request, 'VALIDATION_FAILED', 'This phone number is already registered. Sign in or recover your existing account.', 422, $exception->errors());
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $exception) {
            return $this->problem($request, 'REGISTRATION_BUSY', 'Please wait a moment and try again.', 503, [], true);
        }

        Auth::guard('web')->login($user, false);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $user->setRelation('portalClient', Client::where('user_id', $user->id)->first());
        app(PortalOtpNotifier::class)->sendVerification($user);

        return $this->withClientSession($request, (new AuthUserResource($user))->resolve($request), $user, 201);
    }

    public function verify(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'code' => ['required', 'digits:6'],
        ]);

        if ($validator->fails()) {
            return $this->problem($request, 'VALIDATION_FAILED', 'Please enter the six-digit verification code.', 422, $validator->errors()->toArray());
        }

        $user = Auth::guard('web')->user();
        if (app()->environment('staging') && $user && !$this->stagingCustomer($user)) {
            return $this->problem($request, 'UNAUTHENTICATED', 'A staging customer session is required.', 401);
        }
        if (!$user) {
            return $this->problem($request, 'UNAUTHENTICATED', 'Your verification session has expired.', 401);
        }

        if ((string) $user->otp !== (string) $request->input('code')) {
            return $this->problem($request, 'OTP_INVALID', 'The verification code is invalid.', 422);
        }

        if ($user->otp_expires_at && now()->greaterThan($user->otp_expires_at)) {
            return $this->problem($request, 'OTP_EXPIRED', 'The verification code has expired.', 422);
        }

        $user->verified = true;
        $user->otp = null;
        $user->otp_expires_at = null;
        $user->save();
        $request->session()->regenerateToken();

        return $this->success($request, null);
    }

    public function resendVerification(Request $request)
    {
        $user = Auth::guard('web')->user();
        if (app()->environment('staging') && $user && !$this->stagingCustomer($user)) {
            return $this->problem($request, 'UNAUTHENTICATED', 'A staging customer session is required.', 401);
        }
        if (!$user) {
            return $this->problem($request, 'UNAUTHENTICATED', 'Your verification session has expired.', 401);
        }
        if ((bool) $user->verified) {
            return $this->success($request, null);
        }

        $user->otp = random_int(100000, 999999);
        $user->otp_expires_at = now()->addMinutes(10);
        $user->save();
        app(PortalOtpNotifier::class)->sendVerification($user);
        return $this->success($request, null);
    }

    public function requestPasswordReset(Request $request)
    {
        $validator = Validator::make($request->all(), ['identifier' => ['required', 'string', 'max:255']]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'Enter your email address or phone number.', 422, $validator->errors()->toArray());

        $identifier = strtolower(trim((string) $request->input('identifier')));
        $user = $this->customerLogin($request, $identifier);
        $client = $user instanceof StagingCustomerCredential
            ? $user->client : app(PortalCustomerAccess::class)->clientFor($user);
        if ($user && $client) {
            try {
                app(\Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge::class)->send($user);
            } catch (\Throwable $exception) {
                // Keep the public response identical for known and unknown accounts.
                \Illuminate\Support\Facades\Log::warning('Portal password recovery email failed.', ['user_id' => $user->id]);
            }
        }

        return $this->success($request, null);
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'identifier' => ['required', 'string', 'max:255'],
            'code' => ['required', 'digits:6'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the password fields.', 422, $validator->errors()->toArray());

        $identifier = strtolower(trim((string) $request->input('identifier')));
        $user = $this->customerLogin($request, $identifier);
        $client = $user instanceof StagingCustomerCredential
            ? $user->client : app(PortalCustomerAccess::class)->clientFor($user);
        if (!$user || !$client || ($user instanceof User && !$user->verified)) {
            return $this->problem($request, 'OTP_INVALID', 'The verification code is invalid.', 422);
        }
        $lock = \Illuminate\Support\Facades\Cache::lock('portal-password-reset:'.$user->id, 15);
        if (!$lock->get()) return $this->problem($request, 'RECOVERY_BUSY', 'Please wait a moment and try again.', 409);
        try {
        if (!app(\Modules\CustomerPortalApi\Services\Portal\PortalPasswordChallenge::class)->consume($user, $request->input('code'))) {
            return $this->problem($request, 'OTP_INVALID', 'The code is incorrect or expired. Request a new code if needed.', 422);
        }
        if ($user instanceof StagingCustomerCredential) {
            $user->setCustomerPassword($request->input('password'));
            return $this->success($request, null);
        }
        DB::transaction(function () use ($user, $request) {
        $user->forceFill([
            'password' => Hash::make($request->input('password')),
            'remember_token' => Str::random(60),
            'otp' => null,
            'otp_expires_at' => null,
        ])->save();
        DB::table('customer_portal_bff_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        });
        event(new PasswordReset($user));
        return $this->success($request, null);
        } finally { $lock->release(); }
    }

    public function verifyPassword(Request $request)
    {
        $validator = Validator::make($request->all(), ['password' => ['required', 'string']]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'A password is required.', 422, $validator->errors()->toArray());
        $user = $request->attributes->get(StagingCustomerCredential::class) ?? Auth::guard('web')->user();
        if (app()->environment('staging') && $user && !$this->stagingCustomer($user)) {
            return $this->problem($request, 'UNAUTHENTICATED', 'A staging customer session is required.', 401);
        }
        if (!$user || !Hash::check($request->input('password'), $user->password)) {
            return $this->problem($request, 'CURRENT_PASSWORD_INVALID', 'The current password is invalid.', 422);
        }
        if ($user instanceof User) {
            $request->session()->put('portal_recent_auth_at', now()->timestamp);
        }
        return $this->success($request, null);
    }

    public function changePassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'currentPassword' => ['required', 'string'],
            'nextPassword' => ['required', 'string', 'min:8'],
        ]);
        if ($validator->fails()) return $this->problem($request, 'VALIDATION_FAILED', 'Please correct the password fields.', 422, $validator->errors()->toArray());
        $user = $request->attributes->get(StagingCustomerCredential::class) ?? Auth::guard('web')->user();
        if (app()->environment('staging') && $user && !$this->stagingCustomer($user)) {
            return $this->problem($request, 'UNAUTHENTICATED', 'A staging customer session is required.', 401);
        }
        if (!$user || !Hash::check($request->input('currentPassword'), $user->password)) {
            return $this->problem($request, 'CURRENT_PASSWORD_INVALID', 'The current password is invalid.', 422);
        }
        if ($user instanceof StagingCustomerCredential) {
            $user->setCustomerPassword($request->input('nextPassword'));
            return $this->success($request, null);
        }
        $user->password = Hash::make($request->input('nextPassword'));
        $user->save();
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        return $this->success($request, null);
    }

    private function withClientSession(Request $request, array $data, $user, $status = 200)
    {
        $bff = app(PortalBffService::class);
        if ($bff->isMobileRequest($request)) {
            $issued = $bff->issueMobileForUser($user, $request);
            return $this->success($request, $data, $status, [
                'mobileSession' => [
                    'token' => $issued['token'],
                    'csrfToken' => $issued['csrf'],
                    'expiresAt' => $issued['session']->expires_at->toIso8601String(),
                ],
            ])->withHeaders(['Cache-Control' => 'no-store']);
        }

        $response = $this->success($request, $data, $status);
        if (!$bff->configured() || !$bff->authorizeServiceRequest($request)) {
            return $response;
        }

        $issued = $bff->issueForUser($user, $request);
        return $response->withHeaders([
            'X-NWC-BFF-Session' => $issued['token'],
            'X-NWC-BFF-CSRF-Token' => $issued['csrf'],
            'Cache-Control' => 'no-store',
        ]);
    }

    public function logout(Request $request)
    {
        if ($request->attributes->has(StagingCustomerCredential::class)) {
            StagingCustomerCredential::logout($request);
            return response()->noContent();
        }
        $bff = app(PortalBffService::class);
        if ($bff->isMobileRequest($request)) {
            $bff->revokeMobileToken($request);
        } else {
            $bff->revokeAssertion($request);
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent(204)->withHeaders([
            'X-Request-ID' => (string) $request->attributes->get('portal_request_id'),
        ]);
    }
}
