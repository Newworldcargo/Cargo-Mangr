# Staging mobile real-time updates

[Live location integration for mobile and dispatch](mobile-live-location.md) covers the optional foreground stream added in 1.4.0.

Customer, Agent and Driver each use a private [Centrifugo](https://centrifugal.dev/docs/transports/client_api) connection. REST still owns all data, permissions, offers, availability and custody. Socket updates are optional. Older app versions can continue polling unchanged.

## App integration

1. After mobile sign-in POST an empty JSON object to /api/v1/mobile/{role}/realtime/token on staging.newworldcargo.com. Use role customer, agent or driver from the active app. Send its bearer token, Accept application/json and X-NWC-Mobile-Client 1. Customer also sends X-CSRF-Token from the current native session. No account IDs or channels are accepted as authority.
2. Read data.url, data.token and data.expiresIn (300 seconds). Use the Centrifuge JavaScript SDK with its JSON WebSocket transport, server-side subscriptions and getToken callback. Connect to wss://staging.newworldcargo.com/connection/websocket with no query parameters. Keep credentials in memory. Never send the REST bearer token to the socket.
3. Listen on the client for publication and connected. The server attaches one device channel. Do not call newSubscription or publish. On connected, fetch a fresh dashboard and reconcile pending assignments or notifications. On a publication with data.type equal to refresh, coalesce concurrent requests and fetch the latest REST state. A refresh carries no assignment ID, location or customer information.
4. Reuse the same authenticated POST to renew the ticket. Disconnect and clear visible operational state on logout, grant loss, account change or HTTP 401/403. Refresh Customer CSRF on 419. Honor Retry-After on 429. Use REST on connection failure or 503. Reconnect with jitter and avoid rapid repeated token requests. Close the socket in the background and resync on foreground.

~~~ts
import { Centrifuge } from 'centrifuge';

// ticket() unwraps data from the authenticated endpoint for this app.
// refresh() coalesces REST reads and ignores responses from old sessions.
const initial = await ticket();
const client = new Centrifuge(initial.url, {
  token: initial.token,
  getToken: async () => (await ticket()).token,
});
client.on('connected', refresh);
client.on('publication', event => {
  if (event.data?.type === 'refresh') refresh();
});
client.connect();
// Disconnect on logout, app background or account change.
~~~

## What triggers a refresh

- An offer first signals the Agent. After acceptance the assigned Driver can see the offer. Subsequent dispatch changes signal the relevant operational devices.
- Receiving, presenting and confirming delivery also signal the owning Customer. Existing Customer notifications and dashboard reads remain authoritative.
- Availability changes signal that app's current devices. Operators changing grants or assignments in unrelated legacy screens may not generate events. Refresh at offer expiry, periodically and on resume.

Signals are best effort and can be repeated or coalesced. Read /activity?after=... as documented in [mobile operations](mobile-operations.md). Keep a low-frequency reconciliation timer even when connected. On disconnect fall back to foreground REST polling at 30 seconds with jitter. Missing signals do not invalidate receipts. Background push is outside this contract. Foreground GPS sharing uses a separate opt-in flow.

The relay checks current devices, password binding, explicit grant version or Customer ownership before publishing. Revocation prevents renewal and excludes the device from future recipient selection. An existing transport can stay connected until ticket expiry. REST checks authorization again for every read and write.

## One-time service location

Location is opt-in. First integrate [current stop selection](mobile-current-stop.md). The selecting device alone can receive and answer a prompt. A stop selection never implies permission to share GPS. Never start GPS at login, when going available, on reconnect or from a timer. No Customer GPS publisher exists. The customer can still choose their own pickup and delivery details while booking. Never use reconciliation polling for location. Keep prompts, envelopes and coordinates out of logs, analytics, notifications and local storage.

1. The Customer dashboard returns locationAssignments with id, shipmentId and state. Treat these as candidates. Laravel rechecks the owner, active shipment, dispatch, revisions and operator grant. Only assigned (Agent pickup) and in_transit (Driver delivery) qualify. No offer, handover, awaiting confirmation or completed job qualifies. Refresh the dashboard when the customer opens tracking.
2. Connect before requesting. Customer uses its existing ticket and native CSRF header. Dispatch uses the authenticated web session, normal web CSRF header and staging Basic protection. POST an empty JSON object to /api/v1/mobile/dispatch/assignments/{id}/location/ticket to get a session-bound ticket. The dispatcher must have permission to manage this shipment and cannot be impersonating another user.
3. On a user tap, POST {} to /api/v1/mobile/{customer|dispatch}/assignments/{id}/location/request. Use JSON with no query string for every operation. The data object has requestId, assignmentId, requestedBy and expiresAt (Unix seconds). One request per minute per assignment for each audience. Acceptance says nothing about device connectivity. If the socket disconnects or no result arrives within 45 seconds show “Location unavailable”. Do not retry automatically.
4. The device that started the current stop receives those fields plus type location.request. Verify the assignment and expiry. Ask the operator to share with the named audience once. Require foreground state and OS permission. No background collection. If declined, POST {"requestId":"<uuid>","decision":"decline"} to /api/v1/mobile/{agent|driver}/assignments/{id}/location/reply. To share, send decision share plus foreground and consent both true, latitude and longitude in decimal degrees, accuracyMeters greater than zero and at most 100, and capturedAt in Unix seconds from a new fix taken after the prompt and less than 20 seconds old. These flags are app attestations. The app must enforce them. Only one reply is accepted per prompt.
5. The viewer receives type location.ready with requestId and an opaque envelope. Match the outstanding request and immediately POST {"envelope":"<opaque value>"} to the corresponding /location/read endpoint using the same viewer session. It checks access again. The result has status unavailable or shared, expiresAt and, if shared, latitude and longitude rounded to three decimal places and capturedAt. Discard immediately on expiry, background, logout, change of assignment or loss of access. The earlier of the request deadline and sample age of 20 seconds applies.
6. Treat 410 as expired or already used, 422 as invalid input, 429 as a cooldown and 503 as unavailable. Never replay a reply or envelope after reconnect. The application stores only short-lived request metadata, cooldown and replay markers in cache. It sends encrypted results through the gateway with no history, no location database or GPS queue. Expired file-cache entries may remain on disk until cleaned. Use a shared expiring cache with atomic add across Laravel replicas. Exclude these routes from body capture by external infrastructure.
