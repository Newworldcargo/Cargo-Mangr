# Driver and Agent onboarding in staging

Each app uses its own base path. Use `/api/v1/mobile/driver/onboarding` in Driver and `/api/v1/mobile/agent/onboarding` in Agent. Send JSON with `Accept: application/json`. Customer and Admin retain their existing entry points. An identity can have one application per app.

## Start a session

| Request | Fields | Result |
| --- | --- | --- |
| POST /session | identifier, password | A verified existing login can apply even without an app grant. Admin and branch identities are excluded. |
| POST /email/send | None | Sends a code to the enrolled account email, HTTP 204 |
| POST /email/check | code | Confirms inbox access for this application session, HTTP 204 |
| POST /phone/send | phone | Sends a verification code to the configured QA phone for this user, HTTP 204 |
| POST /phone/check | phone, code | Verifies the applicant phone for this application session, HTTP 204 |
| POST /documents | version, kind, file | Adds or replaces one document on an editable draft using multipart form data |
| DELETE /documents | version, kind | Removes a document |
| GET /application | None | Current application, feedback and access state |
| PUT /application | action, version, kind, details | New state after a save, submission or withdrawal |
| DELETE /session | None | Ends the application session with HTTP 204 |

The session call returns `data.application_token` and `data.expires_in` in seconds. Use that bearer token for all subsequent calls. The token expires after 30 minutes and stops working after password rotation. Keep it separate from operational tokens. Never log the token, verification code, password or submitted personal data.

Read the application first. The response has `data.app`, `active`, `status`, `version`, `kind`, `details`, `documents`, `verification_channels`, `email_confirmed`, `phone_verified` and `feedback`. A new application starts at version 0. If active, use the app's normal auth login. The last application decision may remain approved after revocation. Check active for current eligibility.

## Use an existing staging identity

Use the Customer account identifier and password on each enabled app. An administrator may grant Agent and Driver access directly through Users → App access. This skips the application and all application verification steps. Check active before showing a wizard. A customer grant does not change the admin login. No application session may authorize an operational request.

The staging Customer API and onboarding sessions require an enrolled database identity. Configure NWC_STAGING_OTP_USERS as a JSON map of approved user IDs to their exact login emails. Preserve the existing customer profile and password. Keep the general mail driver on log. Sensitive customer data copied from production must remain inaccessible to unenrolled users. The legacy invite registration path is not exposed through staging Nginx. Use the existing admin creation workflow to add identities.

## Verify a self-service application

Read verification_channels from GET /application. Choose **one** available channel. Use email when SMS is unavailable. For email, POST /email/send with an empty JSON object followed by POST /email/check with code as a six-digit string. The application session and app must match. Allow one minute between sends. Codes expire in ten minutes or after five incorrect attempts. Save or submit in the same session. Email confirmation records access to the enrolled account email only. The server leaves the login email verification date and phone verification status unchanged.

Approval remains a separate admin decision. A verified contact does not grant app access. The applicant must still provide a valid phone number. Direct admin grants do not send a code.

### Optional SMS verification

Use the applicant's own international number with a leading plus and 8 to 15 digits, without spaces. Zambian numbers use +260 followed by nine digits beginning with 6, 7 or 9. Pass the same number to both phone endpoints and in details.applicant_phone. Pass the code as a string to preserve leading zeroes. The server limits resends to once per minute per user. Complete the check within ten minutes. The provider may expire a code earlier.

Save or submit with the same application token after verification. A successful check alone does not change the stored draft. Once saved, the verified timestamp persists for that number. Changing or removing the number clears that evidence. A failed or expired code returns 422. A missing provider configuration or unauthorized test number returns 503. Rate limiting returns 429. This flow does not change the shared login phone or recovery settings.

## Save and submit

Use action `save` for incomplete drafts. Supply the entire current details object on every save. The server replaces the previous details. Use `submit` after verification and completion of the required fields. The example uses fictional details. Supply the applicant phone and complete either verification channel. For example, an external Agent can submit the following payload.

```json
{
  "action": "submit",
  "version": 0,
  "kind": "partner",
  "details": {
    "national_id": "QA-ID",
    "applicant_phone": "+12025550123",
    "service_area": "Lusaka",
    "business_premises": "Sample office",
    "organization": "Example Logistics",
    "partner_reference": "QA-123"
  }
}
```

| App | Kind | Required strings in details |
| --- | --- | --- |
| Agent | staff | national_id, applicant_phone, staff_reference, service_area |
| Agent | partner | national_id, applicant_phone, organization, partner_reference, service_area, business_premises |
| Driver | driver | national_id, applicant_phone, country_code, responsible_mobile, responsible_name, licence_number, licence_class, licence_expiry, plus fleet or vehicle information |

For drivers, supply either fleet_reference or both vehicle_registration and vehicle_type. Format licence_expiry as YYYY-MM-DD. It must still be valid on approval. The existing Driver admin form calls responsible_name and responsible_mobile the owner name and phone. The owner may be the driver. Supply the owner's calling code separately in country_code, for example 260. Supply the national digits in responsible_mobile without a trunk prefix. Only applicant_phone undergoes SMS verification. Identity name and email come from the signed-in user.

These fields are mandatory on submission. Clients using the earlier contract can save partial drafts. Reviewers should request changes for older submissions missing verification.

Use the returned version for the next update. While submitted or under_review, the only applicant change is `withdraw` with the current version. Drafts, withdrawals, requests for changes and rejections allow resubmission. HTTP 409 means refresh state before continuing. HTTP 422 includes validation errors. Obtain a fresh application session after HTTP 401.

## Optional supporting documents

Save a draft before uploading. Send a JPEG, PNG or PDF up to 1 MiB per file. Use the current application version and one of the following document kinds.

| Application | Allowed kinds |
| --- | --- |
| Driver | identity, licence, vehicle |
| Staff | identity, employment |
| Partner | identity, business, premises |

Each upload or removal returns the new application version and the list of document kinds. Reusing a kind replaces its file. Changing application kind deletes the old files. During review, documents are read-only and available to authorized administrators as downloads. The API returns no public URLs. Encrypted files remain associated with the application until removed or the application is deleted. File format checks do not scan for malware. Use synthetic evidence only in staging. Establish scanning and retention rules before a production rollout.

## Review and manual provisioning

Top administrators use **Users → App access → Review mobile applications**. Verify the applicant and reference against business records. Reviewers can start a review, request changes, reject or approve. Reasons except the approval note are visible to the applicant. Keep sensitive data out of notes. Approval requires a verified branch selection and confirmation. A staff claim requires existing staff membership and branch access. A partner grant records an organization and branch. A Driver grant links an existing eligible profile or creates one.

[Direct provisioning](mobile-app-grants.md) remains available without an application. A direct grant closes an outstanding request as provisioned. Neither path changes the existing login type or grants permissions to manage shipments. Submitted details are encrypted with the Laravel application key. Protect the key across deployments. Deleting a login removes its application data. Decision history is retained separately.

## Staging deployment

1. Back up staging and inspect migration status. Confirm that the staging device grants migration and the five 2026_12_30 migrations ran in order. Refresh configuration and route caches. Use a persistent shared cache.
2. Enroll the intended staging logins and configure the dedicated NWC_STAGING_OTP_* settings. Each enrolled account receives codes at its registered email. Use separate database grants for each operational app. Leave NWC_STAGING_AGENT_USER_IDS and NWC_STAGING_DRIVER_USER_IDS empty for database-only access.
3. SMS is optional. To enable it use a dedicated [Twilio Verify service](https://www.twilio.com/docs/verify/api/verification-check) and set NWC_STAGING_VERIFY_ACCOUNT, NWC_STAGING_VERIFY_TOKEN and NWC_STAGING_VERIFY_SERVICE in staging only. Set NWC_STAGING_VERIFY_RECIPIENTS to a JSON object mapping user IDs to their approved international test phone numbers. Keep debug disabled.
4. Exempt only the listed methods and paths on the staging hostname. Keep unknown routes, registration, and the admin dashboard protected. Never embed staging Basic Auth credentials in apps.
5. Run scripts/identity-regression.sh and scripts/identity-regression.sh --full in a disposable checkout. Never put personal credentials into automated account reset fixtures. Test self-service applications using an enrolled account without an active grant. Use synthetic evidence for file uploads. Do not enable staging routes in production.
