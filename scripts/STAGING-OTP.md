# Email codes for enrolled staging accounts

Use the isolated staging Laravel checkout. Keep APP_ENV set to staging, APP_DEBUG off, APP_URL set to https://staging.newworldcargo.com and global mail on log or array. Only the dedicated OTP transport sends these messages.

NWC_STAGING_OTP_USERS maps each enrolled users.id to its exact login email. Verify both before enabling an account. Codes go directly to that address even when the user enters a phone number. No shared destination or request-provided recipient is used. Do not enroll unrelated accounts from the copied database. Admin recovery stays separate.

Set the following values in the private staging environment and clear the Laravel configuration cache. Use a verified sender and dedicated SMTP credentials. Use port 587 for STARTTLS or 465 for implicit TLS.

```dotenv
NWC_STAGING_OTP_USERS='{"101":"customer@example.test"}'
NWC_STAGING_OTP_FROM=sender@example.test
NWC_STAGING_OTP_HOST=smtp.example.test
NWC_STAGING_OTP_PORT=587
NWC_STAGING_OTP_USERNAME=replace-me
NWC_STAGING_OTP_PASSWORD='replace-me'
```

Replace the example identity and settings before testing. Run `python3 scripts/staging-auth.py` for configuration and in-memory checks. Follow [the recovery guide](../docs/mobile-recovery.md) for private session checks and intentional resets. A successful forgot-password response protects account privacy and does not guarantee delivery. SMTP acceptance is recorded without the recipient or code. Check the recipient mailbox for delivery.

To stop delivery, clear the dedicated SMTP credentials and refresh the staging configuration cache. Clearing the enrolled accounts also disables their staging Customer access.
