# Mobile identity implementation plan

## Compatibility baseline

Keep existing staff sign-in, session cookies, admin screens, manual provisioning, numeric roles, ACL assignments, branches and shipment policies unchanged. Keep existing API paths, request fields and response formats for installed apps. Preserve profile IDs, financial ownership and audit history. Do not merge accounts by email, name or phone. Retain the separate Customer recovery credential where the owner has privileged access.

The first delivery adds tests only. Run `scripts/identity-regression.sh` in an isolated checkout as described in [Shared identity safeguards](shared-identity-safeguards.md). MobileAccessTest covers the staff permission and branch boundary during access changes and an existing Customer with partner and Driver grants. These checks cover authentication and grants. They do not prove shipment authorization.

## Delivery order

1. **Verify the gap on a disposable database.** Exercise one assigned delivery using a Customer with a Driver grant and a dedicated Driver as the control. Record the current web and mobile outcomes. Check missing, archived, reassigned and revoked profiles. Leave working paths in place. If no mobile operation exists, capture its required behavior in a new test before adding an endpoint.
2. **Pilot one read-only Driver operation.** Resolve the identity from the Driver session on the server. Recheck the current grant version, active branch, driver profile and shipment assignment. Deny other app tokens and stale grants. Expose only fields needed for that delivery. Keep the existing web authorization service unchanged. Start with a disabled staging flag and enable only for a designated test user.
3. **Expand individually.** Add delivery updates only after testing reassignment and duplicate requests. Check Agent branch and action permissions independently for staff and partners. Keep Customer queries scoped to their existing client. Test that pending applicants cannot operate and that admin-created access still works. Require a separate decision on privileged account recovery before unifying credentials.
4. **Add optional Google sign-in after access checks pass.** Link a verified provider identity to a proven existing login. Require independent proof for conflicting accounts. Apply the same app access rules and retain password login. Never grant a role through provider sign-in.

## Release and rollback

For each runtime change, run the focused and full isolated suites. Compare against the baseline, including skips. On staging, verify a current mobile build and the staff dashboard before and after enabling the pilot. Check staff login, existing sessions, branch visibility, dispatch, reports and billing with permitted and denied users. Exercise browser checks separately. Confirm revoking one app leaves unrelated access intact.

Stop rollout on any unexpected permission, ownership, session or response change. Disable the pilot, invalidate its sessions and repeat the staff checks. Revert the isolated runtime commit if needed. Keep production deployment separate from staging acceptance.
