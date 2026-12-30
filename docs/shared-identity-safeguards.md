# Shared identity safeguards

This first change protects logins while the existing Driver, Customer, Branch and Staff screens remain in use. It adds no tables, app grants or production routes. It does not activate a new login type, merge accounts or renumber existing roles.

## Rules under test

- A routine profile edit preserves the primary role. Missing, null and empty password fields preserve the password and remember token. An explicit password change on a dedicated profile rotates the token.
- A shared login cannot change email or password through an individual Cargo profile. Use the central identity workflow for account-wide changes. The controller does not silently reassign a missing link to a new login.
- Removing a Driver, Customer or Branch through its Cargo screen checks every selected record before deletion. A conflicting role or another linked profile blocks the batch. Archived profiles are included. A dedicated driver with shipment or mission history cannot be hard-deleted.
- The Users screen rejects login deletion when a Branch, Customer or Driver profile is still linked. These safeguards cover the named controllers. They do not replace per-action authorization or enforce constraints on direct SQL.
- An archived or missing driver cannot operate on a shipment through ShipmentOperationAccessService. The staging Driver session endpoint rechecks the active profile. It does not permanently revoke a cached token on archival, so a separate session-revocation step is needed before implementing reactivation.

## Repeatable checks

Use a separate development checkout with matching Composer dependencies including PHPUnit, PHP 8.3, pdo_sqlite and writable Laravel runtime directories. Never use a deployed checkout or link its storage. The runner uses an in-memory database, temporary app key, array mail and no live UAT flags.

```bash
scripts/identity-regression.sh
scripts/identity-regression.sh --full
```

Set PHP_BIN to the appropriate executable if PHP 8.3 is not the default. Run the focused suite for changes to profiles, roles, permissions, sessions or onboarding. Run the full suite before release. Investigate any change to failures or skips. SQLite cannot verify InnoDB lock behavior.

## Before enabling shared provisioning

1. Test concurrent profile linking, revocation and bulk removal on a disposable MySQL copy. Verify that every writer locks the identity consistently and rechecks authorization.
2. Walk through the actual dashboard as each permitted and denied role. Confirm validation errors are visible, branches are enforced, and both individual and bulk actions respect authorization.
3. Add explicit app grants, assignment scope, audit records and session revocation. Include those links in lifecycle checks. Replace hard deletion with an explicit deactivation workflow for shared records.
4. Reconcile existing staff roles and account permissions with an audited dry run. Verify selected staff permissions and additional branch assignments survive edits. Preserve legacy admin and customer access.
5. Exercise the protected production route and mail configuration checks, including absence of preview endpoints and staging OTP overrides. Do not copy staging data or credentials into production.
