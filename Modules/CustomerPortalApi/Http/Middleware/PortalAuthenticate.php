<?php

namespace Modules\CustomerPortalApi\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Illuminate\Support\Facades\Auth;
use Modules\CustomerPortalApi\Services\Portal\CustomerContext;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;

class PortalAuthenticate
{
    public function handle(Request $request, Closure $next)
    {
        // A Customer-only token never authenticates the privileged owner in the web guard.
        if ($request->attributes->get(StagingCustomerCredential::class) instanceof StagingCustomerCredential) {
            return $next($request);
        }
        $bff = app(PortalBffService::class);
        $mobileUser = $bff->authenticateMobileToken($request);
        if ($bff->isMobileRequest($request) && $request->bearerToken() !== null && !$mobileUser) {
            return $this->problem($request, 'UNAUTHENTICATED', 'The mobile session is invalid or expired.', 401);
        }
        if ($mobileUser) {
            Auth::guard('web')->setUser($mobileUser);
        }

        $hasBffHeaders = !$bff->isMobileRequest($request)
            && ($request->bearerToken() !== null || (string) $request->header('X-NWC-Customer-Assertion', '') !== '');
        $bffUser = $bff->authenticateAssertion($request);
        if ($hasBffHeaders && !$bffUser) {
            return $this->problem($request, 'UNAUTHENTICATED', 'The server portal session is invalid or expired.', 401);
        }
        if ($bffUser) {
            Auth::guard('web')->setUser($bffUser);
        }

        if (!Auth::guard('web')->check() || (app()->environment('staging')
            && !\Modules\CustomerPortalApi\Services\Portal\StagingOtp::customer(Auth::guard('web')->user()))) {
            return $this->problem($request, 'UNAUTHENTICATED', 'A valid customer session is required.', 401);
        }

        if (!$request->is('api/v1/auth/logout')
            && app(\Modules\CustomerPortalApi\Services\Portal\PortalEmailRequirement::class)->needsRecovery(Auth::guard('web')->user())) {
            return $this->problem($request, 'EMAIL_REQUIRED', 'Add an email you can access to recover your customer account.', 403);
        }

        if (!app(CustomerContext::class)->client()) {
            return $this->problem($request, 'FORBIDDEN', 'This account is not enabled for the customer portal.', 403);
        }

        $user = Auth::guard('web')->user();
        $googleVerified = !$mobileUser && !$bffUser && $request->hasSession()
            && $request->session()->get('portal.google_verified_customer') === (string) $user->id;
        if ($googleVerified) {
            $request->attributes->set('portal_google_verified', true);
        }

        if (!$user->verified && !$googleVerified && !$request->is('api/v1/session', 'api/v1/auth/logout')) {
            return $this->problem($request, 'CONTACT_UNVERIFIED', 'Verify your account before continuing.', 403);
        }

        return $next($request);
    }

    private function problem(Request $request, $code, $message, $status)
    {
        return new JsonResponse([
            'error' => [
                'code' => $code,
                'message' => $message,
                'retryable' => false,
            ],
            'requestId' => $request->attributes->get('portal_request_id'),
        ], $status, [
            'X-Request-ID' => (string) $request->attributes->get('portal_request_id'),
        ]);
    }
}
