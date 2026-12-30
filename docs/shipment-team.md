# Shipment Team on staging

Use **Shipment Team → Drivers → Driver approvals** or **Shipment Team → Agents & Partners**. The first page is also available from Create Driver. Both pages use the existing Laravel session, branch assignments and Roles & Permissions. No mobile build change is required.

1. Choose **Add driver** or **Add Partner Agent**, then **Check account** with the exact login email. The lookup is read-only. Multiple matches require manual reconciliation. The original driver creation form also redirects an existing email to confirmation.
2. Check the identity, branch and driver details or partner organization. Confirm eligibility and enter a reason. For new people, set a password through the new account form. A pending request creates no account, driver or operational access.
3. A different authorized reviewer opens the same page. Review the details, give a reason and approve or reject. The requester, last editor and target cannot approve. Only a top administrator may manage an administrator identity. Approval or removal of that membership requires the acting administrator's own password.
4. Approval links the verified login, creates the driver record when needed or grants the partner Agent access. Web roles, existing passwords and dispatch permissions stay unchanged. Staff agents keep their staff assignments. An existing staff Agent grant cannot be silently converted into an external partnership.
5. Suspend to stop access. Deactivate to remove membership without erasing the identity or shipment history. Open the member details and choose **Request reactivation** to start a new lookup and approval. A driver archived outside this workflow needs separate review. Reassign work before a planned suspension. Revoking a grant invalidates associated operational sessions and can interrupt outstanding work. There is no automatic transfer of custody.
6. Partnership changes require a fresh approval. Finish active assignments before changing the partnership. Cancelling or rejecting a request removes its encrypted submission data. Decisions retain the request identity, branch, reason and reviewer.

## Employee or partner

For an existing verified employee, select **Internal staff** under **Agent type**. Only branches shared by the requester and the employee are selectable. The backend checks the active staff profile and branch access again at approval. An internal grant needs no partner organization or purchased float. A later staff archive or loss of branch access stops that grant from authenticating.

For an external agent, select **External partner** and enter the trading name. This is the default for new applicants and existing logins. Approval opens the app. A new external membership also needs approved [float and commission terms](operator-wallet.md) and sufficient funds to go online. New terms require a second top administrator. Existing memberships without an engagement classification retain their previous behavior until enrolled.

## Permissions

Top administrators retain their administrative authority. Other authorized staff require the relevant manage and view permissions, branch access and the action permission. Impersonation cannot be used. No new permission is automatically assigned to staff.

| Action | Drivers | Agents & Partners |
| --- | --- | --- |
| List | manage-drivers and view-drivers | manage-partners and view-partners |
| Submit | create-drivers | create-partners |
| Edit | edit-drivers | edit-partners |
| Approve or reject | approve-drivers | approve-partners |
| Suspend | suspend-drivers | suspend-partners |
| Cancel or deactivate | delete-drivers | delete-partners |

The pre-existing driver directory still lists active profiles. The approvals page includes pending and suspended records. Existing web drivers receive no automatic mobile grant. The separate top-admin App access and applicant review tools retain their prior scope for unmanaged accounts. A pending or managed Shipment Team membership must be handled through Shipment Team.

## Mobile contract and deployment

The Agent and Driver authentication and operations contracts are unchanged. Authenticate through the endpoint for the app. A missing, suspended or superseded grant cannot start or maintain its operational session. A new approval requires a new sign-in. Never use an operational token for web administration. Administrator password recovery stays on the web.

Apply migration 2026_12_30_000011_scope_admin_mobile_grants before enabling the routes. The two Laravel-authenticated staging paths are /en/admin/shipment-team/link-driver and /en/admin/shipment-team/partners. Permit GET, HEAD and POST for these localized routes in the staging browser sign-in map. Keep unrelated routes protected. Production rollout requires separate review.

Run ShipmentTeamTest, MobileAccessTest and the identity regression suite in an isolated checkout. The tests use disposable data. Verify the two lookup prompts on staging without submitting real requests.
