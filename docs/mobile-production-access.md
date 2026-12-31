# Production access preparation · 31 December 2026

This release adds opt-in manual Agent and Driver grants and operator sessions. Keep all switches off until a production-equivalent database restore, real devices and operational endpoints have passed acceptance. Production was not changed.

## Capabilities

All three flags default to false. The production origin must be an explicit HTTPS origin without a trailing slash matching APP_URL. Use the actual approved host. Debug must be disabled and the cache must persist. Refresh configuration and route caches for the correct environment as part of the release. Never reuse staging route caches or credentials.

| NWC_MOBILE_ACCESS_ADMIN | NWC_MOBILE_OPERATOR_SESSIONS | Production behavior |
| --- | --- | --- |
| false | either | No new routes |
| true | false | Top administrators can grant and revoke app access through Users → App access |
| true | true | Also exposes the role-specific login, me and logout endpoints |

Set NWC_MOBILE_PRODUCTION_ORIGIN only in the target environment. Existing staff session, permission, branch and impersonation rules remain in force. Approvals must target a distinct verified person. A matching current access event and eligible profile or partnership are required. QA allowlists, legacy cache tokens and staging devices confer no production access. Password-only operator login excludes administrator and MFA identities until a second-factor flow is verified. Recovery, Google sign-in, self-onboarding, wallet purchases, assignment changes and fleet permissions are separate work. The Customer portal continues to use its existing guards.

## Read-only pilot

With both switches above enabled, NWC_MOBILE_OPERATOR_READS=true adds GET dashboard, assignments, activity and wallet under /api/v1/mobile/{role} for agent and driver. Apply the operator_read_schema migration first. It fills in missing operational tables and retains existing records on rollback. A current grant and a session for that role are required on every read. No work actions are offered. Going online can incur float charges, so availability changes, purchases and custody writes remain disabled. Switch off reads and refresh route and configuration caches to return to session-only access.

## Sessions and rollout

Apply the additive mobile_operator_sessions migration before enabling access. It supplies the partner field when the earlier preview-only migrations skipped it. It does not import preview users. Production stores a digest of a random bearer token and binds each session to its role, password and grant revision. Sessions have a 30-day absolute expiry. A logout deletes the current token. A changed password, revoked grant or different role invalidates access. Retain the application's normal secret storage and clear session state on 401. Schedule deletion of expired session records before broad rollout.

Switch off operator sessions first to stop access and retain admin revocation. A switch disables access without deleting saved sessions. If permanently withdrawing a grant, revoke it before re-enabling. Avoid rolling back shared partner data. Confirm rollback by checking the production route list and the existing staff login in an isolated candidate.

## Acceptance evidence

A local production-mode boot on disposable SQLite checked route registration with all flags disabled, admin only and all enabled. The last configuration registered three auth paths and four reads under api/v1/mobile. Tests cover a missing onboarding schema, role mismatch, 30-day expiration, revocation, password binding, debug mode, origin mismatch and disabled defaults. This is not a production certification. Rehearse MariaDB migrations, session cleanup, matching app runtime, OTP and authenticated devices before launch.

[Staging and release audit](nwc-platform-audit.md) · [Fleet planning and GPS rehearsal](../deploy/matching/README.md)
