# Mobile operations on staging

[Live location integration for mobile and dispatch](mobile-live-location.md) covers the optional foreground stream added in 1.4.0.

[OpenAPI contract](mobile-operations.openapi.yaml) · [Current-stop integration for mobile developers](mobile-current-stop.md)

The backend contracts below follow the dashboard notes in [Agent](https://github.com/Greenwebb/ncw-agents/blob/7f3ae65fac78adc58b29f1a04353860e1ca61c50/docs/dashboard-integration.md), [Driver](https://github.com/Greenwebb/nwc-driver/blob/3255d265439a1eb7ee243505599863d6c0d907bb/docs/dashboard-integration.md) and [Customer](https://github.com/georgemunganga/new-world-cargo-mobile/blob/2630c583b5e6a7aa63f234e1f90d796d25aafa2e/docs/dashboard-integration.md). The published Agent and Driver builds still need adapters for the new endpoints. No changes to their existing login or session schemas are required.

## Transport

Use https://staging.newworldcargo.com/api/v1 with JSON, Accept application/json, X-NWC-Mobile-Client 1 and the bearer token for the current app. [Authentication details](mobile-auth-backend.md). Send X-CSRF-Token from the native Customer session on Customer writes. Requests return a data envelope. On 401 or 403 immediately clear operational data. Do not retain destinations across logouts or account switches. Re-read after 404 or 409. Correct invalid fields or references on 422. Respect Retry-After on 429.

Use the [private WebSocket connection](mobile-realtime.md) for foreground refresh signals. REST is authoritative. Read on login, resume, reconnect, expiry and after writes. Without a socket, poll activity every 30 seconds in the foreground with jitter and backoff. No APNs, FCM, emergency dispatch or background alert delivery is implied.

## Agent and Driver

Replace {role} with agent or driver. Every request checks the live device, password, explicit grant version, active branch and applicable profile. No user or branch ID is accepted as authority. An application token or preview-only grant cannot operate.

| Method and path under /mobile/{role} | Body or query | data |
| --- | --- | --- |
| GET /dashboard | none | role, userId, displayName, branch {id,name}, availability, offers, active, today, week, timezone, serverTime, vehicle, support, emergency |
| PUT /availability | {"available":true,"revision":0} | available, revision, updatedAt |
| GET /assignments | ?page=1 | items, hasMore. Up to 50 entries sorted by dispatch position then ID |
| POST /assignments/{id}/scan | {"reference":"BOX-1"} | Matching accepted item. No custody change |
| POST /assignments/{id}/actions | action, revision, reference when required | Committed receipt |
| GET /current-stop | none | currentStop or null, busy |
| POST /current-stop/start | assignmentId, revision | Current selection for one-time requests |
| POST /current-stop/end | sessionId | Remaining selection, if any |
| GET /activity | ?after=0 | events, nextAfter, hasMore. Up to 50 events in ascending ID order |

Availability starts off at revision 0. Use the latest revision and display the acknowledged value. Availability is independent per app and grant. Going offline prevents new acceptance and leaves existing obligations intact. Dispatch may queue an offer while offline. Daily and Monday-based weekly counts cover collected, handovers and delivered for mobile assignments under the current grant. These are counts of recorded milestones, not performance estimates.

An item includes id (assignment ID), shipmentId, revision, state, actions, expiresAt, status_id, code, position, stop, packages and custodian. Use actions for buttons. Partition incoming offers, assigned work and custody by state. Each item represents one shipment, including all its package rows. This pilot cannot confirm partial handovers. Quantity and weight come from the package rows. A missing record is not a measured zero. The server withholds address, label and package data until acceptance. Each operator sees only their own leg. Stop includes kind, address and navigationVerified=false. Display the text address but do not infer coordinates, navigate automatically or upload location from the stop screen. See [one-time service location](mobile-realtime.md#one-time-service-location) for explicit requests. The ordered list is a manifest, not an optimized route.

The published Driver lookup GET /mobile/driver/deliveries/{shipmentId} still returns only id, code and status_id=5. Without an explicit legacy pilot user it requires an accepted mobile assignment in that status. Other dispatch statuses are available through assignments. A 404 here does not mean the manifest is empty.

## Customer

Keep GET /profile, /notifications, /shipments, /invoices and /bookings?per_page=50. Use GET /mobile/customer/dashboard for full counts of pendingBookings, shipments, delivered and unpaidInvoices plus awaitingConfirmation entries with id, shipmentId, revision and code. Counts do not provide a payable balance. Privileged authentication-only credentials cannot read shipments, invoices or dashboards.

The existing POST /bookings/quote, POST /shipment-drafts and POST /shipment-drafts/{id}/submit handle signed pricing and staff review. Booking acceptance and dispatch remain staff actions. Submission does not itself assign a parcel. Additional file uploads and payment execution are outside this staging proxy change.

POST /mobile/customer/assignments/{id}/confirm with {"received":true,"revision":7} only after the owner has received the shipment. Use the returned assignment revision. The Customer must have the owning profile and a valid native session and CSRF token. The result is a receipt. A presentation and a confirmation each create a Customer database notification. No outbound messaging is sent.

### Recover an interrupted Customer confirmation

Use the Customer bearer session and `X-NWC-Mobile-Client: 1`. Call `GET /api/v1/mobile/customer/assignments/{id}/confirmation?revision=7` with the assignment ID and **pre-confirmation** revision saved on the device. This read has no CSRF requirement and never changes custody, payments or notifications.

On 200, compare `data.assignmentId` and numeric `data.shipmentId` with the saved pair. Require revision 8 for input 7, actor `customer`, action `confirm`, state `delivered` and a valid receipt UUID. The other fields match the existing confirmation response. Only the current owner can retrieve the latest assignment's matching committed event.

A 404 leaves the result unresolved. This includes missing evidence, replacement assignments, wrong revisions and inaccessible shipments. Refresh the authorized dashboard and show the result for review. Never resend confirmation automatically or infer failure from a missing result. On 401/403 stop and clear the session view. Correct invalid input on 422 and back off on 429. Keep the existing shipment proof flow available to older apps.


## State transitions

| Current state | Actor | Action | Next state |
| --- | --- | --- | --- |
| agent_offer | Agent | accept or decline | driver_offer or declined |
| driver_offer | Driver | accept or decline | assigned or declined |
| assigned | Agent | collect | collected |
| collected | Agent | release | handover |
| handover | Driver | receive | in_transit |
| in_transit | Driver | present | awaiting_customer |
| awaiting_customer | Customer | confirm | delivered |

Both offers share one expiry. Decline ends the mobile offer without changing the existing web dispatch. Accept requires availability. Collect, release, receive and present each require the matching printed shipment code or barcode in reference. Use the apps' plain label parser. Scanning alone never transfers a shipment. The Agent retains custody until the Driver acknowledges. The driver cannot confirm final delivery. Customer confirmation is the proof in this pilot. There is no signature or photo capture.

Receipts contain id (event cursor), assignmentId, revision, receipt (UUID), actor, action, state and occurredAt. A repeated action at its original revision returns the same committed receipt. Persist the original request for retries. Do not advance the revision speculatively. The activity feed adds notification for events from other actors. Scope the cursor to the signed-in account and grant, drain hasMore and deduplicate by receipt. Refresh the list instead of deriving authorization from history.

## Provisioning for staging operators

1. After the identity migrations, apply 2026_12_30_000008_create_mobile_operations, 2026_12_30_000009_mobile_realtime_delivery and 2026_12_30_000010_mobile_service_stops in order before deploying the corresponding readers. Follow the [gateway runbook](../deploy/realtime/README.md) for private real-time delivery. Deploy routes/mobile-operations.php alongside routes/api.php. Keep any VPS-only warehouse routes. The staging auth script renders the exact Nginx methods and paths, preserves any Customer network gate and restores the previous map on probe failure.
2. Use three distinct approved test logins for a single delivery. One person may hold all three app grants but cannot sign off both ends of a transfer. Use an eligible staging Customer who can confirm receipt, an Agent at the branch and the active assigned Driver there. Use only a designated test shipment. Do not repurpose records from the production copy.
3. After staff review, queue the shipment through the existing dispatch screen with the Driver selected. Use an eligible standalone shipment with a valid label, destination, no cash to collect, no flag, no mission and no consignment. Pre-existing missions and financial workflows keep their existing controls.
4. For a local portal booking use [Phase 4 dispatch and invoice review](mobile-phase-4.md). Open **Dispatch → Mobile delivery** to issue the bill, verify customer payment and send the offer. A trusted staging operator can also send the offer using the command below with user IDs for the last two arguments. Both paths enforce the same payment and custody checks.

~~~sh
php artisan mobile:offer SHIPMENT_ID AGENT_USER_ID DRIVER_USER_ID --position=1 --minutes=30
~~~

5. A declined or expired offer can be reissued. If a link changes during custody, stop and reconcile with dispatch. No automatic transfer to a replacement driver occurs. Receiving and final confirmation update the shipment and client milestones, revision and both Cargo history logs. No billing, role, branch or web policy changes occur.
6. Optional NWC_MOBILE_BRANCH_CONTACTS is a JSON object keyed by branch ID with support and emergency strings. NWC_MOBILE_DRIVER_VEHICLES is keyed by Driver profile ID with branchId, registration and type. Use verified operational records only. Missing values are null. Applicant declarations and private staff numbers are not authoritative.

For rollback restore the prior proxy map and code, retain receipts and reconcile any in-progress work. Do not drop custody history. Run scripts/identity-regression.sh --full in the isolated checkout and python3 -B tests/scripts/test_staging_auth.py for proxy checks.
