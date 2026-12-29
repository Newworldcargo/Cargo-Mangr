# Phase 1 staging authentication

Use only the isolated Laravel checkout under /srv/nwc-staging on feature/mobile-staging-api. Keep the normal mailer on log or array, APP_DEBUG=false, APP_ENV=staging, APP_URL=https://staging.newworldcargo.com and the existing persistent isolated cache. No migrations are included. Do not enable global SMTP or SMS. Leave the production release, admin web login, queues and CI unchanged.

## One-time setup

Use three verified synthetic users with working test passwords in /srv/nwc-staging/shared/mobile-test-credentials.json (root owned, mode 600). The JSON contains customer, agent and driver objects with email and password. The customer needs one active customer profile. Keep the agent and driver ID lists configured, and ensure the driver has a drivers.user_id record. Admin accounts are excluded. Use three distinct test accounts. Do not add copied customer records.

Edit only the staging .env locally, keeping it out of Git. Replace every sample value. OTP_USERS maps numeric users.id to the exact synthetic login email. OTP_TO is the only approved QA mailbox. Use a staging-only SMTP credential with a verified sender, preferably restricted by the provider to this recipient. Port 587 requires STARTTLS. Port 465 uses implicit TLS.

```dotenv
NWC_STAGING_OTP_USERS='{"101":"customer@example.test","102":"agent@example.test","103":"driver@example.test"}'
NWC_STAGING_OTP_TO=qa@example.test
NWC_STAGING_OTP_FROM=sender@example.test
NWC_STAGING_OTP_HOST=smtp.example.test
NWC_STAGING_OTP_PORT=587
NWC_STAGING_OTP_USERNAME=replace-me
NWC_STAGING_OTP_PASSWORD='replace-me'
```

The sender, destination and SMTP host must be real. The customer login should be valid for portal use. Never put secrets on a command line or in chat. Anyone with mailbox access can recover these synthetic accounts. New customer registrations require explicit ID/email approval before using resend. Unknown accounts get a generic response and no email.

## Run

From the staging Laravel root after pulling the branch, run as the deploy user with sudo access.

```bash
php artisan config:clear
php artisan route:clear
python3 scripts/staging-auth.py --sessions
```

Confirm every role passes before proceeding. Do not rerun --apply unless changing Nginx. If Composer uses an authoritative classmap, rebuild the staging autoload map for StagingOtp. The OTP check in --sessions uses an in-memory transport. It cannot confirm email delivery.

For real email and password changes, allow at least 65 seconds between commands to avoid shared login throttling. Only one operator should run them. No other process should edit the credential fixture during the tests.

```bash
python3 scripts/staging-auth.py --otp-reset customer
python3 scripts/staging-auth.py --otp-reset agent
python3 scripts/staging-auth.py --otp-reset driver
```

Each step verifies the test user's credentials and allowlist first. Confirm the role, choose a new unique test password and enter the actual code in the VPS terminal only. The command changes that test password and replaces its value in the root-only JSON file. If an HTTP timeout or interruption leaves mobile-test-credentials.json.pending, reconcile it with the actual test login before retrying. The script never prints passwords or codes. If no mail arrives, check the staging SMTP provider and sender verification privately. Do not share raw SMTP logs.

## Device test

Use staging builds from the same feature branch. An old APK may have a different server or auth flow. Customer requires the approved network. Agent and Driver use the Staging connection screen. For each app sign in using the new test password, force-stop and reopen online, check the same account is restored, then sign out and reopen to confirm no session returns. Test a second device with a saved session during a password reset. It must lose the old session when it next validates. For a device-driven password reset, keep the protected test fixture in sync. Operational dashboards are separate.

To disable real staging delivery clear NWC_STAGING_OTP_USERS and the dedicated SMTP settings, clear staging configuration cache and revoke the dedicated credential. Do not change the global mailer.
