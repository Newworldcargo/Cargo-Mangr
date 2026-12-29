# Staging mobile recovery rollout

Deploy feature/mobile-staging-api from Cargo-Mangr before testing the matching Agent and Driver branches. Preserve staging-only changes. The staging device-grant migration below is required before testing. Check php scripts/mobile-auth-smoke.php --migrations-only and verify customer_portal_bff_sessions is available for session revocation. Refresh the staging route cache and verify php artisan route:list --path=api/v1/mobile.

Add just this rule to the existing staging Nginx method and request URI map alongside login, me and logout. Keep the default Basic authentication policy.

    ~^POST:/api/v1/mobile/(agent|driver)/auth/password/(forgot|reset)(?:\?.*)?$ off;

Validate with nginx -t and reload on staging. Empty POST requests accepting JSON should give Laravel 422 for all four paths. The homepage, admin and unrelated APIs must still require Basic authentication.

Use only approved synthetic users with unique email addresses and a log or sandbox mailer. The portal skips .invalid destinations. Enter email or unique phone plus password on the staging sign-in screen. Earlier clients may still send email. OTP always goes to the registered email. Only verified allowlisted staff (2), clients (4) and drivers (5) can recover here. Drivers must also have a driver record for driver access. Admin recovery is unchanged.

For each role test Forgot password, the 60-second resend timer, a wrong code, a valid six-digit code within 10 minutes, rejection of the used code, old session rejection and new sign-in. The authenticated password reset changes the synthetic password. Update the protected test fixture after a reset. Never paste codes, credentials or mail logs into tickets. Run the existing mobile auth smoke test again. Do not run RefreshDatabase tests on staging.

Mobile role tokens remain isolated from customer portal privileges. This patch does not grant access to live orders or register new accounts.

## Remembered staging devices

From the staging Laravel checkout only, confirm the isolated staging database and environment. Run these commands before signing in again.

```sh
git pull --ff-only origin feature/mobile-staging-api
php artisan config:clear
php artisan migrate --path=database/migrations/2026_12_29_000001_create_staging_mobile_grants.php
python3 scripts/staging-auth.py --sessions
```

The session smoke test ages only the newly created synthetic Customer login to prove automatic renewal, then revokes it. Agent and Driver checks require role-specific database grants. OTP tests remain separate. Never run RefreshDatabase on a shared server.

New approved staging logins have per-device grants without an idle timeout. A grant stores a digest and a password binding. The Customer grant can renew only its original, unrevoked portal session after online checks. Only verified synthetic accounts on the approved Customer list qualify. Old logins retain their old lifetimes. Device logout revokes that device. Password reset invalidates all previous sessions. Removal of role access blocks authentication. A lost device should be revoked immediately. Keep staging isolated.

- [x] Local PHP syntax and isolated grant tests for device separation, password binding, revocation and environment checks.
- [ ] VPS migration and live session smoke test.
- [ ] Physical restart and OTA tests for all three roles, including denied network access and reconnection.
