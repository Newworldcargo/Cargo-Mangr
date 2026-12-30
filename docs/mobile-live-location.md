# Live location for the active service stop

[OpenAPI 1.4.0](mobile-operations.openapi.yaml) · [Current stop](mobile-current-stop.md) · [Existing private WebSocket](mobile-realtime.md) · [Staging service](../deploy/location/README.md)

The Agent or Driver app gets a GPS fix and posts it to Laravel. The Customer or staff map fetches a current position from Laravel when its existing private Centrifugo socket signals a change. The phones never connect directly. Keep Google Maps, permission prompts, marker animation and device GPS in the client. Never submit Google credentials. No geofencing, route history or automatic custody changes.

## Integrating the existing screens

- Agent My orders can share for the selected assigned collection. Driver Trips can share for the selected in_transit delivery. Use assignment id, not shipmentId or the delivery lookup code. Each person has one selected stop. Sharing ends at the stop boundary.
- Keep Driver Show my location local. Only begin live sharing after the operator chooses the audience and explicitly agrees to share during the selected stop. Keep the consent indicator and stop action visible. Local GPS permission alone is insufficient. One-time share or decline remains independent.
- Customer shipment detail matches shipmentId to the customer's locationAssignments from GET /customer/dashboard. Dispatch must already have permission to manage the shipment and a web session. Do not fetch a vehicle's other stops. If an operator enables Customer access the existing refresh signal can trigger rechecking an open shipment detail. Never open watchers for the entire manifest.

## Requests

POST JSON to https://staging.newworldcargo.com/api/v1/mobile/{role}/assignments/{assignment}/location/live/{operation} without query parameters. Use the same bearer and X-NWC-Mobile-Client 1 as mobile operations. Customer also sends X-CSRF-Token. Dispatch uses the protected web session, Basic Auth and web CSRF instead. Connect the existing private socket first. All successful responses have a data envelope. Times are Unix seconds. Keep IDs and coordinates in memory only.

### Sending positions

1. Select the [current stop](mobile-current-stop.md) and retain sessionId. For role agent or driver, POST start. Send only the audiences explicitly selected. Example values are illustrative.

~~~json
{"sessionId":"f9d4db6b-ec96-4680-b860-2f3339262c54","foreground":true,"consent":true,"audiences":["customer","dispatch"]}
~~~

~~~json
{"data":{"liveId":"0c8328bf-8596-427c-a7eb-f7c49c074c75","expiresAt":1798632075,"demandUntil":0,"serverTime":1798632000}}
~~~

2. Retain the returned liveId for this run. A zero demandUntil means no viewer. Leave GPS uploads off. On location.demand send renew immediately. Renew with sessionId, liveId and foreground true every 30 seconds if no successful update in that period. Start, renew and update return the same lease shape. Each extends the sender for at most 75 seconds, bounded by the selected stop. Renewing does not transmit a point.
3. While demandUntil is in the future, send one fresh point per interval regardless of viewer count. Target 15 seconds moving, 30 seconds stationary, minimum five seconds between accepted points. Stop collecting for sharing when demand lapses. Respect both deadlines locally, using serverTime and a monotonic timer. Obtain a fresh fix when demand resumes. POST update as follows.

~~~json
{"sessionId":"f9d4db6b-ec96-4680-b860-2f3339262c54","liveId":"0c8328bf-8596-427c-a7eb-f7c49c074c75","foreground":true,"sequence":1,"capturedAt":1798632010,"latitude":-15.40012,"longitude":28.29013,"accuracyMeters":18}
~~~

4. Use the device fix timestamp in whole seconds, never upload time. Sequence and capture time must both increase within a run. Acceptable age is 0–19 seconds. Accuracy must be positive and at most 100 metres. No cached point from before current demand. Do not queue or replay samples offline. These fields are device attestations and cannot prove delivery.
5. On withdrawal, background, logout, change of audience or switching stops, stop GPS immediately. POST end with sessionId and liveId before ending the current stop. The response has sharing false. Discard IDs. Following a lost start response, end the selected stop or let the lease expire before a fresh opt-in. Never silently restart after expiry.

### Receiving positions

For customer or dispatch send {} for each operation. While a map is visible POST watch initially, on reconnect and every 25 seconds to renew interest. A watch lasts up to 45 seconds. It returns the latest authorized position, or null until a fresh fix is available. If no sharing is active show unavailable. Do not continually retry watch after an error.

~~~json
{"data":{"watchUntil":1798632045,"serverTime":1798632011,"position":{"latitude":-15.4001,"longitude":28.2901,"accuracyMeters":18,"capturedAt":1798632010,"sequence":1,"expiresAt":1798632055}}}
~~~

- On location.changed coalesce concurrent reads and POST snapshot for the open detail. It returns the same shape without extending interest. The signal has no coordinates or identifiers. A reconnecting viewer recovers the latest fix through watch. No historic trail is available. Ignore responses from a previous screen or watch generation. Discard delayed results older than the current capture time.
- Draw an approximate point with its reported accuracy and age. Rounding to four decimals introduces additional uncertainty. Show stale after 30 seconds and clear by the earlier of position.expiresAt or watchUntil. Clear immediately on denial, end, stop change, app background or account switch. Never infer that a person is offline from a missing point.
- POST unwatch on close. It returns watching false. The last viewer leaving removes the point and signals the sender to renew and pause. An abrupt disconnect can leave demand until lease expiry. No background collection or periodic backend polling of phones is required.

## Failures and limits

401/403 means clear access. 404 means no eligible stop or audience. 409 means start already active, stale sequence or no demand. Renew to check demand and discard the failed sample. 410 means clear an expired or ended subscription. Recheck the selected stop. 415/422 means correct JSON or sample fields. 419 means refresh Customer or web CSRF. On 429 honor Retry-After. On 503 stop presenting live information and retain ordinary shipment operations. Never substitute simulated positions.

The pilot allows 12 watchers per stop, 36 calls per device and 72 per grant or viewer account per minute. End and unwatch bypass these Redis counters. Ordinary live traffic has an outer allowance of 240/minute per mobile IP and 72/minute per dispatch user. End and unwatch each have a separate allowance of 60/minute per mobile IP or dispatch user. Mobile tickets allow 15/minute per authenticated login and 60/minute per IP, separate from the ordinary API budget. See the [capacity review](mobile-architecture.md). Test with physical phones under shared wireless networks, app switching, denied permissions, low accuracy, reconnection and changing stops before release.
