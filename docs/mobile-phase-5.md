# Phase 5 · Local delivery incidents

The Customer, Agent and Driver repositories were checked at the [reviewed commits](mobile-client-review.md). The latest Agent and Driver adapters include confirmed report and tender commands. The mobile developer still needs to verify the UI and physical return scans. A draft, a phone call or an empty manifest never proves submission or a custody transfer.

## Operator contract

Use the existing Agent or Driver bearer session, JSON and `X-NWC-Mobile-Client: 1`. All paths below start at `/api/v1/mobile/{role}`. Never send coordinates, cash amounts, customer details or incident narratives to this endpoint.

1. Reload `GET /assignments?page=1` and follow pagination. Keep the exact assignment ID and revision. The additional fields on each item are `reportableIssues` (array), `incidentStatus` (null, review, return_authorized or tendered) and `canTenderReturn` (boolean). Preserve these fields in the app's manifest mapper. Continue using the existing decline action on offers.
2. On explicit confirmation send `POST /assignments/{assignment}/incidents` with `{"action":"report","revision":6,"issue":"delivery_failed"}`. Use a value from the refreshed item's reportableIssues.
3. On success stop location sharing and reload. An open incident clears ordinary actions, blocks customer confirmation and invalidates the service stop. The original state and custodian stay visible. A new stop needs fresh consent after resuming.
4. Only when canTenderReturn is true, the custodian at the branch scans the parcel and sends `{"action":"tender","revision":8,"reference":"BOX-1"}` to the same endpoint. The operator keeps custody until branch receipt. Use the actual revision returned by the manifest.

| Assignment state | Agent | Driver |
| --- | --- | --- |
| assigned | pickup_failed, reassignment | reassignment |
| collected | handover_failed, reassignment, parcel issues | — |
| handover | handover_failed, reassignment, parcel issues | handover_failed, reassignment |
| in_transit | — | delivery_failed, reassignment, parcel issues |
| awaiting_customer | — | disputed_delivery, delivery_failed, parcel issues |

Parcel issues are `missing`, `damaged` and `return_to_branch`.

### Showing review progress in Agent and Driver

The assignment list and scan response now include an optional `incidentReview` on each item. It is null without an open hold. Older builds can ignore it. The reviewed `manifestItem` mapper currently drops it. Preserve this object when adding a case number and deadline to the existing hold display.

```json
{"incidentStatus":"return_authorized","incidentReview":{"id":12,"reviewBy":"2026-12-31T14:30:00+00:00","overdue":true,"claimed":true}}
```

Show the incident ID as a support reference. Render the UTC deadline in local time. Use the server's overdue and claimed flags. Neither value grants a physical action. Keep using `incidentStatus`, `actions`, `custodian` and `canTenderReturn` for permissions. Refresh on screen focus and manual reload. A reviewer change alone does not advance the assignment revision or send a refresh signal. Do not retain review data after logout or grant loss. No additional polling is required.

### Receipts and network failures

A 200 response wraps the existing activity receipt in `data`. Check assignmentId, actor, action (`report_delivery_failed` in the example, or `tender`), unchanged state, revision exactly one greater and a nonempty receipt. Use the existing activity cursor to look for that same event after an uncertain write. Extend the app matcher for these new actions. Never infer success from a different assignment or automatically repeat a physical action. An identical retry at the original revision by the same authorized operator returns the original receipt. Refresh before deciding what can happen next.

401 or 403 requires checking the session or access. 404 may indicate a replacement assignment. 409 requires a refresh. 422 indicates invalid fields or a scan mismatch. Do not retry on a timer. An unavailable or revoked custodian must be escalated to staff. There is no override that simulates their scan.

## Staff workflow

Use **Dispatch → Open incidents → Mobile delivery**. Existing branch and manage-dispatch checks apply. Impersonation and decisions by the customer or either operator on that job are blocked. The queue flags overdue open cases for escalation after `NWC_INCIDENT_REVIEW_MINUTES` (default 30). This is a visual prompt. It sends no external messages and never releases a parcel automatically.

- Verify custody and record a reason. Resume keeps the team. A contested handover needs a new Agent release and a contested presentation needs a new Driver presentation.
- Before collection, release the assignment, select the replacement driver in Dispatch if needed and send a fresh offer. Both operators must accept again.
- After collection, authorize return, wait for the custodian's scan, then scan the parcel on physical receipt at the branch. This closes the assignment and restores branch stock. Reissue through the usual checked offer flow.
- Each step records an actor and receipt. The review deadline starts at the initial report. Wait for Finance to reconcile disputed money separately. A hold preserves reserved float. Closing without delivery releases the reservation and creates no delivery fee, commission, payout or refund. Existing daily charges are unchanged.

### Incident review ownership

Use **Dispatch → Overdue incidents** for open physical incidents whose original deadline has passed. The counter covers the manager's accessible branches, independent of the search text. The open and overdue manager queues show the earliest deadline first. Conversation support remains a separate queue. Refresh to see changes.

- **Claim review** assigns the current manager. Unclaimed cases retain the existing decision workflow. Once claimed, only the reviewer can decide until another eligible manager takes over or the reviewer releases the case.
- **Release review** and **Take over review** require a short internal reason. Never enter customer contacts or payment details. The latest ten reviewer changes appear on the open case. The audit table retains earlier changes. No reviewer notes go to the mobile apps.
- A claim does not change the custodian, deadline, assignment revision or wallet. An authorized return still requires both physical scans. The owner stays assigned while waiting for a return. A replacement manager can take over even if the previous reviewer has lost access.
- The server checks branch permissions, excludes job participants and impersonation, and serializes changes against the incident. A 409 means refresh before acting. A previous decision receipt remains valid after an identical retry.

Deploy the additive `2026_12_31_000008_mobile_incident_ownership` migration before the new Dispatch code. Preserve this history on rollback. Reconcile open claims with branch managers before reverting to a version that ignores ownership. No mobile build or new mobile request is required.

## Customer boundaries

Customer support and operator incidents are separate. A Customer support case does not confirm delivery, trigger an automatic hold or change custody. A customer disputing receipt should withhold confirmation and contact support.

- For `POST /api/v1/support/cases` with category `local-delivery`, supply the tracking number from the owned local shipment as shipmentNumber. Identical active requests for that user, number, subject, detail and initial attachment reuse the case (200). A new case returns 201. General support keeps its existing behavior.
- Refresh the customer's selection before cancelling a pickup, pending shipment or requested return. Pass its revision in If-Match. A stale selection returns 409. A pickup cancellation leaves the shipment intact. Self-service shipment cancellation excludes paid, invoiced, mission and consignment shipments. Contact staff in those cases. An active mobile dispatch blocks recipient edits.
- Request physical returns only for delivered shipments. A cancelled shipment is ineligible. An active return is reused. Return cancellation preserves delivery proof.

## Verification

Run the MobileOperationsTest cases matching test_incident with an isolated test database. Exercise both roles and a separate supervisor on devices before rollout, including network loss after a write, revocation and contested handover. Never use live collection prompts for this rehearsal.
