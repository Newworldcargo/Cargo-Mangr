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

## Driver delivery pilot

The isolated tests reproduce the existing web distinction. A dedicated Driver can pass the assigned delivery milestone check. A Customer with a valid Driver grant still receives the Customer web policy. Preserve both outcomes. The legacy mission routes use a separate login mechanism.

The new staging-only read is `GET /api/v1/mobile/driver/deliveries/{shipment}`. Supply the numeric shipment ID and a bearer token from the Driver login. A successful response contains only `data.id`, `data.code` and `data.status_id`. It does not update a shipment, list assignments or grant delivery permissions.

- Leave `NWC_STAGING_DRIVER_DELIVERY_USER_ID` unset to disable the read. To pilot, set it to one verified staging **user ID**, distinct from a client or driver profile ID. The user must have a current explicit Driver grant. Legacy preview sessions with no grant version are excluded.
- Use an isolated test shipment with the granted driver profile in `captain_id`, the same branch and `CAPTAIN_ASSIGNED_STATUS` (5). The dispatch queue can assign a driver without changing status. Queue membership alone does not qualify. Never change a real shipment to exercise this check.
- Expect HTTP 401 for a missing or invalid Driver session, including stale grants. Expect HTTP 404 when disabled, outside the selected account or outside assignment, branch or status scope. Test with the correct token and a second account. Verify the old token fails after revoking and granting again.
- The staging proxy currently protects this path with Basic Auth. Before a phone pilot, deploy the reviewed build with the setting disabled and check the existing staff and mobile routes. Limit any proxy exception to the staging host, GET method and exact numeric delivery path. Verify unrelated endpoints still require Basic Auth.
- Disable the pilot by removing the setting and refreshing staging configuration. Remove the pilot proxy exception if added. No data migration is required.
