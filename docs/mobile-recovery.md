# Staging mobile recovery rollout

Deploy feature/mobile-staging-api from Cargo-Mangr before testing the matching Agent and Driver branches. Preserve staging-only changes. No database migrations are added. Check php scripts/mobile-auth-smoke.php --migrations-only and verify customer_portal_bff_sessions is available for session revocation. Refresh the staging route cache and verify php artisan route:list --path=api/v1/mobile.

Add just this rule to the existing staging Nginx method and request URI map alongside login, me and logout. Keep the default Basic authentication policy.

    ~^POST:/api/v1/mobile/(agent|driver)/auth/password/(forgot|reset)(?:\?.*)?$ off;

Validate with nginx -t and reload on staging. Empty POST requests accepting JSON should give Laravel 422 for all four paths. The homepage, admin and unrelated APIs must still require Basic authentication.

Use only approved synthetic users with unique email addresses and a log or sandbox mailer. The portal skips .invalid destinations. Enter email or unique phone plus password on the staging sign-in screen. Earlier clients may still send email. OTP always goes to the registered email. Only verified allowlisted staff (2), clients (4) and drivers (5) can recover here. Drivers must also have a driver record for driver access. Admin recovery is unchanged.

For each role test Forgot password, the 60-second resend timer, a wrong code, a valid six-digit code within 10 minutes, rejection of the used code, old session rejection and new sign-in. The authenticated password reset changes the synthetic password. Update the protected test fixture after a reset. Never paste codes, credentials or mail logs into tickets. Run the existing mobile auth smoke test again. Do not run RefreshDatabase tests on staging.

Mobile role tokens remain isolated from customer portal privileges. This patch does not grant access to live orders or register new accounts.
