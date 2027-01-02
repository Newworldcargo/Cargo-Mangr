<?php

namespace Modules\CustomerPortalApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\CustomerPortalApi\Models\StagingCustomerCredential;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cookie;
use Modules\CustomerPortalApi\Services\Portal\PortalBffService;

class PortalCsrfMiddleware
{
    // Exact customer operations only. Never expose staff profile or account management.
    private function linkedOperation(Request $request, StagingCustomerCredential $credential): bool
    {
        $uri = $request->route()->uri();
        if (!str_starts_with($uri, 'api/v1/')) return false;
        if (str_starts_with($uri,'api/v1/payments/')) {
            // Only Customer mobile checkout on this linked profile's local booking.
            $invoice = match ($request->method().' '.substr($uri,7)) {
                'GET payments/invoices/{invoice}/intent',
                'GET payments/invoices/{invoice}/checkout',
                'GET payments/invoices/{invoice}/requests/{requestKey}' => $request->route('invoice'),
                'POST payments/intents' => $request->input('invoiceId'),
                'GET payments/intents/{intent}' => \Modules\CustomerPortalApi\Models\PortalPaymentIntent::where(
                    'intent_id',$request->route('intent'))->where('client_id',$credential->client_id)->value('invoice_id'),
                default => null,
            };
            if ((!is_string($invoice) && !is_int($invoice)) || !ctype_digit((string)$invoice)) return false;
            return \App\Models\Transxn::whereKey($invoice)->whereHas('shipment', fn ($q) => $q
                ->where('client_id',$credential->client_id)->where('booking_source','online_booking')
                ->whereExists(fn ($b) => $b->selectRaw('1')->from('online_booking_requests as b')
                    ->whereColumn('b.shipment_id','shipments.id')->whereColumn('b.client_id','shipments.client_id')
                    ->where('b.service','local')->where('b.status','accepted')))->exists();
        }
        return in_array(substr($uri, 7), match ($request->method()) {
            'GET' => [
                'profile', 'reference-data', 'shipments', 'shipments/{shipment}', 'shipments/{shipment}/payments',
                'bookings', 'bookings/{booking}',
                'shipment-drafts', 'shipment-drafts/{draft}', 'shipment-drafts/requests/{key}',
                'shipment-drafts/{draft}/submission', 'invoices', 'invoices/{invoice}', 'payment-methods',
                'wallet', 'wallet/transactions', 'notifications', 'notifications/preferences',
                'saved-places', 'recipients', 'addresses', 'returns', 'returns/{return}', 'pickups/current',
                'support/cases', 'support/cases/{case}', 'shipments/{shipment}/proof-of-delivery',
            ],
            'POST' => ['bookings/quote', 'shipment-drafts', 'shipment-drafts/{draft}/submit',
                'bookings/{booking}/cancel', 'bookings/{booking}/cancellation-feedback'],
            'PUT', 'DELETE' => ['shipment-drafts/{draft}'],
            default => [],
        }, true);
    }

    public function handle(Request $request, Closure $next)
    {
        $bff = app(PortalBffService::class);
        $unsafe = in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if ($bff->isMobileRequest($request)) {
            $exempt = $request->is('api/v1/auth/login')
                || $request->is('api/v1/auth/register')
                || $request->is('api/v1/auth/password/forgot')
                || $request->is('api/v1/auth/password/reset')
                || $request->is('api/v1/telemetry/events');

            if (!$exempt && ($credential = StagingCustomerCredential::fromToken($request))) {
                if (!$request->is('api/v1/session', 'api/v1/auth/logout', 'api/v1/auth/password/change', 'api/v1/auth/password/verify')
                    && !($credential->device() && $this->linkedOperation($request,$credential))) {
                    return $this->problem($request, 'FORBIDDEN', 'Customer authentication only.', 403);
                }
                $provided = (string) $request->header(config('customerportalapi.csrf_header', 'X-CSRF-Token'));
                if ($unsafe && !hash_equals(StagingCustomerCredential::csrf($request->bearerToken()), $provided)) {
                    return $this->problem($request, 'CSRF_TOKEN_MISMATCH', 'A valid CSRF token is required.', 419);
                }
                $request->attributes->set(StagingCustomerCredential::class, $credential);
                return $next($request);
            }

            if ($unsafe && !$exempt) {
                $user = $bff->authenticateMobileToken($request);
                if (!$user) {
                    return $this->problem($request, 'UNAUTHENTICATED', 'The mobile session is invalid or expired.', 401);
                }
                if (!$bff->validMobileCsrf($request)) {
                    return $this->problem($request, 'CSRF_TOKEN_MISMATCH', 'A valid CSRF token is required.', 419);
                }
                auth()->guard('web')->setUser($user);
            }

            return $next($request);
        }

        if ($bff->isBffRequest($request)) {
            if ($unsafe && !$bff->validBffCsrf($request)) {
                return $this->problem($request, 'CSRF_TOKEN_MISMATCH', 'A valid CSRF token is required.', 419);
            }
            return $next($request);
        }

        if (!$request->session()->token()) {
            $request->session()->regenerateToken();
        }

        $token = $request->session()->token();
        $unsafe = in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $exempt = $request->is('api/v1/auth/login')
            || $request->is('api/v1/auth/register')
            || $request->is('api/v1/auth/verify')
            || $request->is('api/v1/auth/password/forgot')
            || $request->is('api/v1/auth/password/reset')
            || $request->is('api/v1/telemetry/events');

        if ($unsafe && !$exempt) {
            $provided = (string) $request->header(config('customerportalapi.csrf_header', 'X-CSRF-Token'));

            if ($provided === '' || !hash_equals($token, $provided)) {
                return $this->problem($request, 'CSRF_TOKEN_MISMATCH', 'A valid CSRF token is required.', 419);
            }
        }

        $response = $next($request);
        $response->headers->set(config('customerportalapi.csrf_header', 'X-CSRF-Token'), $token);
        $response->headers->setCookie(Cookie::make(
            config('customerportalapi.csrf_cookie', 'nwc_csrf'),
            $token,
            120,
            '/',
            config('session.domain'),
            (bool) config('customerportalapi.cookie_secure', false),
            false,
            false,
            config('customerportalapi.cookie_same_site', 'lax')
        ));

        return $response;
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
        ], $status, ['X-Request-ID' => $request->attributes->get('portal_request_id')]);
    }
}
