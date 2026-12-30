# Driver and Agent onboarding in staging

Each app uses its own base path. Use `/api/v1/mobile/driver/onboarding` in Driver and `/api/v1/mobile/agent/onboarding` in Agent. Send JSON with `Accept: application/json`. Customer and Admin retain their existing entry points. An identity can have one application per app.

## Start a session

| Request | Fields | Result |
| --- | --- | --- |
| POST /session | identifier, password | A verified existing login can apply even without an app grant. Admin and branch identities are excluded. |
| POST /register | name, email, password, invite | An invited synthetic user gets an applicant identity with no operational access. |
| GET /application | None | Current application, feedback and access state |
| PUT /application | action, version, kind, details | New state after a save, submission or withdrawal |
| DELETE /session | None | Ends the application session with HTTP 204 |

The first two calls return `data.application_token` and `data.expires_in` in seconds. Use that bearer token for the other three calls. The token expires after 30 minutes and stops working after password rotation. Keep it separate from operational tokens. Never log the token, invite, password or submitted personal data.

Read the application first. The response has `data.app`, `active`, `status`, `version`, `kind`, `details` and `feedback`. A new application starts at version 0. If active, use the app's normal auth login. The last application decision may remain approved after revocation. Check active for current eligibility.

## Save and submit

Use action `save` for incomplete drafts. Supply the entire current details object on every save. The server replaces the previous details. Use `submit` when all fields are filled. For example, an external Agent can submit the following payload.

```json
{
  "action": "submit",
  "version": 0,
  "kind": "partner",
  "details": {
    "organization": "Example Logistics",
    "partner_reference": "QA-123"
  }
}
```

| App | Kind | Required strings in details |
| --- | --- | --- |
| Agent | staff | staff_reference |
| Agent | partner | organization, partner_reference |
| Driver | driver | national_id, country_code, responsible_mobile, responsible_name |

Use the returned version for the next update. While submitted or under_review, the only applicant change is `withdraw` with the current version. Drafts, withdrawals, requests for changes and rejections allow resubmission. HTTP 409 means refresh state before continuing. HTTP 422 includes validation errors. Obtain a fresh application session after HTTP 401.

## Review and manual provisioning

Top administrators use **Users → App access → Review mobile applications**. Verify the applicant and reference against business records. Reviewers can start a review, request changes, reject or approve. Reasons except the approval note are visible to the applicant. Keep sensitive data out of notes. Approval requires a verified branch selection and confirmation. A staff claim requires existing staff membership and branch access. A partner grant records an organization and branch. A Driver grant links an existing eligible profile or creates one.

[Direct provisioning](mobile-app-grants.md) remains available without an application. A direct grant closes an outstanding request as provisioned. Neither path changes the existing login type or grants permissions to manage shipments. Submitted details are encrypted with the Laravel application key. Protect the key across deployments. Deleting a login removes its application data. Decision history is retained separately.

## Staging deployment

1. Back up staging and inspect migration status. Confirm the staging device grants migration has run. Apply the pending 2026_12_30 migrations in order for access events, device versions and applications. Refresh configuration and route caches. Use a persistent shared cache for onboarding sessions.
2. Registration defaults to disabled. To test it, configure NWC_STAGING_APPLICATION_INVITES as nested JSON keyed by app, then lowercase email ending in @staging.example.test, with the SHA-256 hex digest of a unique 64-character random invitation as the value. Share the original privately with the tester. Remove unused invitations to cancel them. Each digest can be redeemed once. Use a password of 12 to 72 characters. This synthetic flow does not verify ownership of real inboxes or enroll anyone in OTP recovery.
3. Existing Nginx Basic Auth rules still apply. The current staging script does not exempt onboarding. Before device testing, arrange access for only the specific onboarding methods and paths above and keep the admin dashboard protected. Never embed staging Basic Auth credentials in apps.
4. Run scripts/identity-regression.sh and scripts/identity-regression.sh --full in a disposable checkout. Verify the review workflow with synthetic data before connecting mobile builds. Do not enable staging routes or invitations in production.
