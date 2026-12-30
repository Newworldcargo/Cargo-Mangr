# Staging mobile access

## What an administrator can do

In staging, open **Users → App access**. Search by an exact email or user ID. Confirm the name and ID before granting access. The search form submits by POST and redirects to a numeric ID. Access requires a top administrator outside an impersonation session. Administrators cannot grant access to themselves or another administrator.

- **Internal Agent** requires a verified login of type 0 or 2, one active staff profile and an active branch from the existing branch access service. Choose one operating branch. Do not assign new dispatch permissions from this screen.
- **External Agent** requires an administrator to verify the organization and choose an active branch. Use the external partner form for a direct grant. This creates no staff membership.
- **Driver** accepts a verified login of type 0, 2, 4, 5 or staging applicant type 6. An existing active Driver profile must match the selected branch. A new profile requires contact details, identity details and explicit confirmation. Review existing Driver records before linking. An archived profile is not automatically reactivated.
- **Revoke** invalidates that app's sessions on their next server check. Granting access again creates another decision, so an older session does not regain access. To change the branch, revoke and then grant again.
- The screen shows the last 20 decisions for that login. Enter a short reason without passwords, codes or identity document numbers.

A grant authorizes the staging app login and session. It does not transfer administrator privileges, add organizational permissions or authorize shipment operations. Driver creation also makes the active Driver profile available to the existing branch dispatch workflow. Revoking app access does not archive a driver or cancel assigned work. Use the existing operations process to reassign work before offboarding.

## Storage and compatibility

The append-only mobile_access_events table stores the app, target, operator, profile, branch, reason and timestamp. The newest event ID for a user and app is the session version. Writers lock the target user and reject a stale form with HTTP 409. This first iteration supports one active branch per app. Staff and driver links are checked again on login and session lookup.

Before any decision, the existing explicit staging fixture configuration remains effective. A revocation overrides that configuration. Legacy fixture tokens count as version zero. New internal Agent and Driver grants require a valid operational profile. The synthetic Agent may not have a staff record. If its fixture access is revoked, create a valid staff link before granting ordinary Agent access. Never copy fixture IDs or staging secrets into production.

Customer login, OTP recipient policy, administrative sign-in and existing manual profile creation are unchanged. A grant does not enroll a new OTP recipient. Drivers and Agents still have separate API audiences. The new management screen and preview login routes are unavailable in production.

## Deployment and rollback

1. Use a disposable checkout for scripts/identity-regression.sh and the full suite. Check both historical staff codes and existing preview logins. Review existing grants and duplicate profiles before rollout.
2. Before deploying to staging, snapshot the staging database, confirm the staging environment and review pending migrations. Ensure the staging device grant table exists, then apply all three 2026_12_30 migrations in order before enabling this branch. See [the onboarding deployment notes](mobile-onboarding.md). Refresh the route and configuration caches. The migration has no backfill.
3. Exercise lookup, grant, denial, revocation and regrant using staging test identities. Confirm that historical roles and client links did not change. Check that staff outside the chosen branch and archived drivers cannot use the app. Check Admin and Customer login separately.
4. For rollback, disable preview access and invalidate outstanding preview sessions before restoring the previous release. Preserve the decisions table and its audit history. Reconcile revocations with the old fixture configuration before reopening access. Reverting code alone can restore old allowlisted access.

## Outstanding work

Open registration, delegated reviewers, organization directories, multiple customer accounts and production app authorization are separate changes. Operational endpoints must enforce app audience, branch, action permission and record assignment. The existing browser-based admin forms and mobile clients need manual acceptance testing before release.
