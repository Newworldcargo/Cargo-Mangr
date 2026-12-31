# Phase 7 · Delivery conversations and support

[Dispatch on staging](https://staging.newworldcargo.com/en/admin/shipments/dispatch) · [Notifications](mobile-phase-7.md) · [Physical incidents](mobile-phase-5.md)

## Who can participate

A conversation belongs to one assignment after both operators accept. Its audience is the verified Customer who owns the shipment, the original Agent and Driver with current matching grants, and authorized dispatch managers at that branch. Show this audience before sending. There are no private side conversations or arbitrary recipients. Every reply and resolution is shared. Only role names appear in mobile history.

Offers have no conversation. A replacement gets a new thread. An original participant can read their previous assignment while ownership, branch and grant checks still pass. Revoked grants and other customers cannot read it. Closed assignments retain history and private read markers. Participants cannot add new messages to them. Staff may finish outstanding support reviews after closure.

## Mobile API

Use `/api/v1/mobile/{role}` with customer, agent or driver from the active session. Use the role bearer token, Accept application/json and X-NWC-Mobile-Client 1. Customer writes also require the native session's X-CSRF-Token. Send JSON, keep all writes out of query strings and use the exact ID returned by the API.

| Method and suffix | Result under data |
| --- | --- |
| GET `/conversations` | items from newest assignment to oldest, up to 25, and hasMore. Continue with ?before=lastAssignmentId. Each item includes assignmentId, shipmentId, state, canSend, unreadCount and lastMessageId (zero for empty). |
| GET `/conversations/{assignment}?after=0` | Assignment summary, messages in increasing ID order, nextAfter, hasMore and support. Read up to 50 at a time. |
| POST `/conversations/{assignment}` | One committed message with id, receipt, actor, action, body, unavailable and occurredAt in UTC. HTTP 200 on creation or an identical retry. |
| POST `/conversations/{assignment}/read` | Acknowledge up to 50 displayed message receipts. Returns assignmentId and receipts in message order. |

Send a new UUID for each deliberate message or escalation. Retain the same requestId and payload through a timeout. Concurrent sends are serialized by assignment. Merging history by receipt prevents duplicates. A reused key with changed text or action returns 409. Never auto-escalate.

```json
{
  "requestId": "c1b678e8-87ec-4c04-b268-b41893ea59dd",
  "action": "message",
  "body": "I am waiting at reception."
}
```

Set action to `escalate` to request staff help explicitly. A second open request returns 409. Reload the thread. Support is null before the first request. Afterwards it identifies the latest review by id, status (open, claimed or resolved), reviewBy in UTC, overdue and closureReceipt. Earlier decisions remain in the message history. A resolved case can be followed by a new request on active work.

- On 401 or 403 refresh authorization and clear cached conversations on logout, role change or revocation. A 404 indicates an unavailable assignment. A 409 requires refresh. A 419 requires a fresh Customer CSRF token. On 422 correct the input. On 429 back off.
- The [existing relay](mobile-realtime.md) sends a generic refresh hint. Fetch changes from the last successful per-account, per-grant and per-assignment cursor. On reconnect or foreground resume reconcile via REST. Do not treat a socket refresh as delivery proof or a read acknowledgement.
- Render plain text only. Limit messages to 500 characters. Common contact, long numeric, credential and URL patterns are rejected. This is a partial filter. Never include contact details, addresses, identity documents, payment credentials, codes or coordinates. There is no attachment upload in chat. Use Customer support for private evidence.
- Bodies are encrypted at rest with the Laravel key. Authorized participants can read history. An unreadable body returns unavailable true. Keep message text out of push payloads, logs and analytics. No automatic history purge is configured. Agree retention and key rotation before production.

## Private read status

Use the existing Customer, Agent or Driver authentication for both reads and acknowledgements. History adds `unread` and `readAt` per message for the requesting account and role. Your own messages are never unread. Other participants cannot see your read time. Reading a list or receiving a refresh signal has no side effects.

When the user sees messages in the foreground, submit their actual receipt UUIDs. Exclude your own messages and unavailable bodies. Use a JSON body like the following, with no requestId or query string.

```json
{"receipts":["205796a2-7158-44b3-b5a3-4f913097394e"]}
```

- Send 1–50 distinct IDs per batch. A malformed batch returns 422. A missing, own or different-thread receipt rejects the whole batch with 404. Use this endpoint only for conversation receipts. Operator activity uses a separate read API.
- A successful retry preserves the first UTC read time. Refresh the list on reconnect and app focus. Read changes do not create new message IDs or trigger a socket broadcast. Reload the affected history page to refresh per-message status across devices.
- Count only the messages in the current thread. The server counts incoming messages across all pages. Never acknowledge through the highest cursor or mark newly arrived messages as read because an earlier request succeeded. On logout or role change discard queued acknowledgements and cached history.
- An acknowledgement has no effect on a delivery, support review, customer notification, commission or wallet balance.

## Staff review

Use **Dispatch → Open support** or **Overdue support**. The clickable overdue count covers all authorized branches and pages, independent of the current search. Support filters show shipments with the earliest review deadline first. Each request shows whether it is unclaimed, yours or claimed by another manager. Select the assignment link and open **Delivery messages**. Verify the assignment number before replying. Staff must have existing dispatch management access. Impersonation is blocked. A participant cannot act as the staff reviewer of their own assignment.

1. Claim the request before resolving. Other dispatchers may reply. Only the current owner can close it.
2. The deadline runs from the original escalation. Configure NWC_SUPPORT_REVIEW_MINUTES in the backend environment, default 30. At the deadline the request appears in Overdue support and another authorized manager can take ownership. This uses server time on refresh. No scheduled worker or external alert is required.
3. Enter a shared resolution and close support. The resolution message receipt is the closure receipt. Closing support never authorizes or resolves a physical incident. Use the separate custody workflow when required.

This feature makes no changes to matching, delivery confirmation, assignment revisions, float, commissions or payments. The mobile UI and device checks remain with the app team. Test a network interruption, wrong account, revoked grant, multi-page thread and overdue handoff before rollout.
