# Phase 7 · Operational notifications and NWC records

## Boundary with the matching engine

[Matching and fulfilment engine v1.1](https://docs.google.com/document/d/1xG5j4ZLGjTgVu-02khjtKu3LOh4s_MIJhFRya9FKMEA/edit) §§ 2, 14, 16, 20 and 24 define a separate NWC pilot. [The staging Go service](../deploy/matching/README.md) handles NWC multi-agent collection drafts for a single office. Laravel delegates sequencing and truck recommendations to Go. Go 0.11 supports business-independent dispatch.delivery plans and [multi-stop route drafts](../deploy/matching/README.md#truck-workflows). No NWC auto-publishing, custody mutation or duplicate assignment writer is enabled. Existing manually directed offers and committed deliveries continue through the [current workflow](mobile-phase-4.md).

| NWC supplies or verifies | Matching engine returns when approved |
| --- | --- |
| Tenant, authenticated actor, verified role, branch and order ownership | A versioned decision scoped to the same tenant and demand |
| Stable order reference, revision, registered origin and destination nodes, parcel counts, units, requirements, verified readiness and time constraints | Feasibility, exclusions, completeness, selected plan and rationale |
| Verified booking price, payment clearance, operator terms, float eligibility and inventory facts | Reservation, offer and assignment state under one capacity authority |
| Consented location observations with observation time and accuracy, evidence references and physical scans | Route proposals, acknowledgements, custody decisions and discrepancies |
| Business records, access checks, evidence retention, customer notices and financial journals | Versioned events for the host to reconcile against its records |

### Generic local dispatch on staging

For the optional local team action, Go ranks two legs through a verified branch handoff with /v1/plans. Laravel remains the only writer of both offers and assignments. The table above describes broader engine capabilities. The current action does not reserve a second job in Go. See the [release gates and operator contract](../deploy/matching/README.md#local-team-matching).

### Integration gates

- Keep the engine behind the Laravel application. Apps continue reading NWC contracts. Do not send customer contact details, identity documents, wallet balances or credentials to a ranking function.
- Before enabling a profile, verify approved units, storage capacity, collection cutoffs, registered nodes and policy version. Do not invent missing facts from a free-text address. Unsupported profiles must produce `PROFILE_DISABLED` before any side effect.
- Use an opaque external reference, trace ID and idempotency key. Supply the expected version on updates. A discovery result is advisory. Only a committed response can justify a notification of confirmed work.
- Bind each demand to one writer at creation. Never run manual and engine offer creation for the same demand. Existing assignments stay with their original writer until closed. Do not retry an uncertain reservation as a fresh manual booking.
- An engine event consumer is deferred. It must deduplicate by tenant and event ID, apply aggregate sequences in order, recover gaps and quarantine conflicting evidence. Preserve the authoritative physical receipt. A notification, socket message or route result cannot post commissions or establish proof of delivery.
- Release the NWC pilot independently after N01–N09 and the NWC fixtures in §23. Start with one facility, one truck and one fixed round. Global capacity across installations requires a shared authority.

## Available now

Use the Customer bearer session with `X-NWC-Mobile-Client: 1` and the session's `X-CSRF-Token` for writes. Paths below are relative to `/api/v1`.

| Method and path | Result |
| --- | --- |
| GET `/notifications` | Up to 100 newest eligible messages under data. Use the notification ID for deduplication and shipmentId for navigation. |
| PATCH `/notifications/{uuid}/read` | The owned notification with unread false. Unknown and out-of-scope messages return 404. |
| POST `/notifications/read-all` | 204. Marks only eligible Customer messages, including older pages. |
| GET `/shipments/{id}/proof-of-delivery` | An owned mobile delivery returns shipmentId, method customer_confirmation, UTC occurredAt and the committed receipt UUID. Pending proof returns null data. |
| GET `/shipments/{id}/proof-of-delivery-document` | The existing filename, mimeType and HTML content contract with escaped receipt and confirmation time. Pending proof returns 409. |

The Customer inbox includes owned mobile shipment updates and recognized legacy shipment notices with a matching ID and tracking code. Unclassified staff and mission alerts stay outside the Customer inbox. The staff notification system is unchanged. Delivery pauses, resumptions and branch receipts use generic in-app text. No incident narrative, staff notes, GPS or contact data is sent in refresh signals. A replay returns the original business receipt without generating another message.

After reconnect, fetch the authorized inbox and current shipment or dashboard again. The existing Agent and Driver activity feed remains scoped by grant and branch. Treat notifications as history. Before presenting a confirmation action, check the latest awaitingConfirmation list. Clear cached state on account change or revoked access. No SMS, email, operating-system push or external settlement is triggered.

The owner confirmation is evidence of an account action. It does not certify the named recipient's identity or signature. Third-party acceptance remains disabled. A branch return, disputed attempt or driver presentation cannot produce an owner receipt. Shipments without a mobile assignment retain the legacy proof flow.

## Operator read receipts

Use the active role bearer token for `POST /api/v1/mobile/{role}/activity/read`. Send JSON containing a receipts array of 1–50 distinct receipt UUIDs from displayed external events. The response is 200 with `data.receipts` in event order. A replay returns the same IDs and leaves the original read times intact. This is a read acknowledgement only. It cannot accept a job, transfer custody or confirm a delivery.

- Call the app's acknowledge helper with the returned IDs. On a timeout, retry only the same receipt list. Never clear a whole cursor range.
- An invalid list returns 422. An unknown, own-action, out-of-scope or wrong-grant receipt rejects the whole batch with 404. On a role change, logout or revocation clear the cached activity and pending acknowledgements.
- On a fresh activity read, acknowledged history remains in events with the same cursor, receipt and revision, a UTC readAt timestamp and notification false. Older apps can ignore readAt. To reconcile across devices, rebuild the activity snapshot from cursor zero. Existing cursors only return newer events.
- Server acknowledgements are per grant. The Phase 8 operator adapters expose readActivity for persistent acknowledgements. Verify screen wiring and restart behavior on devices.

## Mobile handoff

The reviewed Customer build already calls the inbox read paths and server proof document export. Verify download storage, offline refresh and account switches on devices. The latest operator adapters support confirmed incident and tender commands alongside read-only drafts. The mobile UI team still owns wiring and device acceptance. See [Phase 5](mobile-phase-5.md) and [reviewed source commits](mobile-client-review.md).

[Delivery conversations and support reviews](mobile-conversations.md) now have separate routes and deadlines. The Phase 5 custody deadline remains a visual flag in Dispatch. No automated matching is enabled.
