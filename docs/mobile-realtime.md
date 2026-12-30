# Staging mobile real-time updates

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

Signals are best effort and can be repeated or coalesced. Read /activity?after=... as documented in [mobile operations](mobile-operations.md). Keep a low-frequency reconciliation timer even when connected. On disconnect fall back to foreground REST polling at 30 seconds with jitter. Missing signals do not invalidate receipts. There is no background push or GPS streaming in this release.

The relay checks current devices, password binding, explicit grant version or Customer ownership before publishing. Revocation prevents renewal and excludes the device from future recipient selection. An existing transport can stay connected until ticket expiry. REST checks authorization again for every read and write.
