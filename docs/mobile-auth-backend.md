# Mobile authentication on staging

## Password and recovery

For a single verified Customer identity with explicit Agent and Driver grants, all three apps use the same password. Enrollment for staging email delivery must match the exact account ID and email. No account is created or merged through sign-in. Privileged owners with an isolated Customer credential keep their separate authentication-only Customer access. Their Customer password cannot recover their administrator account.

Send JSON with `Accept: application/json` and `X-NWC-Mobile-Client: 1`. The app chooses its own path. Password login accepts `identifier` (email or unique phone) and `password`. The Agent and Driver endpoints also accept `email` from older clients.

| App | Password base | Read session | Login token |
| --- | --- | --- | --- |
| Customer | /api/v1/auth | GET /api/v1/session | meta.mobileSession.token |
| Agent | /api/v1/mobile/agent/auth | GET /api/v1/mobile/agent/auth/me | data.access_token |
| Driver | /api/v1/mobile/driver/auth | GET /api/v1/mobile/driver/auth/me | data.access_token |

The Agent/Driver authenticated `GET .../auth/me` response includes `data.access_version` (positive integer for the exact current access grant; zero only for legacy fixture access). It is not a device token or a new permission. Older apps ignore it; upgraded apps keep it only as an opaque local recovery marker, separate from the account ID. Missing/zero version never proves a previous grant; do not clear an unmatched interrupted action on that basis. The bearer still has to be current for every operational read/write.

Append `/login`, `/password/forgot`, `/password/reset` or `/logout` to the password base and POST. Use a bearer token from the same app to check or end its session. Customer logout also requires `X-CSRF-Token` from `meta.mobileSession.csrfToken`. Agent and Driver share a five-attempt login limit per minute. Respect Retry-After on HTTP 429.

Forgot accepts `identifier` and returns the same response for unknown accounts. A successful response does not confirm delivery. Approved resets go to the account email, including when a phone was entered. Reset accepts `identifier`, a six-digit string `code`, `password` and `password_confirmation`. A successful shared password reset invalidates existing sessions across the three apps. Logging out of one device session leaves the others intact. Changing the password invalidates unused staging codes. The recovery cache key change invalidates pending staging codes at deployment.

## Optional native Google sign-in

The staging routes use GET and POST at `/api/v1/mobile/{app}/auth/google` for customer, agent and driver. They do not use the Customer web Google endpoint. Each app needs its own configured expected server audience. Client IDs can be shared when the apps use the same server audience.

1. Apply only the staging mobile Google links migration after the earlier staging migrations. Configure the relevant NWC_STAGING_GOOGLE_CUSTOMER_CLIENT_ID, NWC_STAGING_GOOGLE_AGENT_CLIENT_ID or NWC_STAGING_GOOGLE_DRIVER_CLIENT_ID. Empty configuration disables that app. Keep the staging proxy protected until configured. Limit any proxy change to those exact staging routes and methods.
2. GET a fresh challenge. Use data.clientId as the expected ID token audience and data.nonce as the Google nonce. The existing verifier requires azp to equal the audience when present. Confirm compatibility with the actual mobile OAuth configuration before rollout.
3. POST nonce and credential (Google ID token) within five minutes. On first link also send link=true and the existing NWC password with explicit user consent. Never log the payload. A rejected link needs a fresh challenge. A successful link applies to the same identity across approved apps. Future Google sign-in needs only a fresh challenge and ID token.
4. Read the same session fields as password login. No admin session or new role is issued. An enrolled verified user with one matching email and current app access is required. Agent and Driver require explicit grants. The hashed Google subject is unique, and a changed email or different subject cannot silently relink the identity. Existing web provider fields are untouched.
5. Check HTTP 401 for invalid, expired or reused challenges, 403 for denied access or missing ownership proof, and 503 for unavailable configuration. Google availability is independent of password sign-in. Disabling Google stops new Google logins. Existing sessions remain subject to normal revocation.

Run scripts/identity-regression.sh in the isolated test checkout. MobileIdentityTest uses temporary signing keys and captures outgoing codes in memory. It does not prove live Google, email delivery or physical device behavior.

### Linked Customer app access on staging

An enrolled administrator with one active matching customer profile can use a separate Customer app password. Setting NWC_STAGING_LINKED_CLIENT_ID to that exact client ID enables the linked customer session on the next mobile sign-in. Existing authentication-only tokens retain their scope. The session remains bound to the customer password, client ID and verified email. It never authenticates the web guard. Remove the setting to disable the linked session.

Send X-NWC-Mobile-Client with value 1 and the bearer token. Include the session CSRF header on writes. The linked session supports customer dashboard, shipment, invoice, wallet and saved payment method reads, booking drafts and submission, notification reads, and customer delivery activity. Account administration, shared profile edits, financial writes and operator access are outside this grant. Staging reference data requires a Customer session. Sign out and sign in again when moving from authentication-only access.

### Staging booking cancellation and route cache

The staging gateway passes POST requests to /api/v1/bookings/{id}/cancel and /api/v1/bookings/{id}/cancellation-feedback for positive numeric IDs. Linked customer sessions require the same CSRF proof, booking ownership and conditional cancellation checks as other Customer sessions. Read the current booking and use its revision as If-Match. Only pending local requests without a linked shipment can be cancelled.

The staging Nginx PHP handler sets APP_ROUTES_CACHE to Laravel's default bootstrap/cache/routes-v7.php for /api/ requests. Other requests use a deliberately absent bootstrap/cache/nwc-web-uncached.php so localized web pages still register at request time. Keep that file absent. After a route change, run php artisan route:clear and php artisan route:cache as nwc-staging. Confirm that the customer endpoints require JSON authentication and that /en/admin/shipment-team/drivers redirects signed-out visitors to /en/admin/login.
