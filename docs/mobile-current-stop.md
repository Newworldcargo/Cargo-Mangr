# Mobile integration guide for pickup and delivery stops

[Live location integration for mobile and dispatch](mobile-live-location.md) covers the optional foreground stream added in 1.4.0.

**Current-stop contract introduced in 1.3.0** · [OpenAPI](mobile-operations.openapi.yaml) · [Shipment lifecycle](mobile-operations.md) · [Socket and one-time location protocol](mobile-realtime.md#one-time-service-location)

This release lets a signed-in operator select which customer may request a single position during a pickup or delivery. It works alongside the existing screens. Selecting a stop does not upload coordinates, confirm arrival or transfer custody. This release adds no background or continuous location collection. Existing apps can continue scanning, handing over and confirming parcels without selecting a stop.

**Compatibility change for location clients.** Location requests now need an active selection. Sharing requires accuracyMeters and a new fix. Handle an empty locationAssignments list or 404 as no location available. An older client can still decline a prompt.

## Fit with existing mobile screens

Reviewed the feature/mobile-staging-api source for both operator apps. The UI and interaction design remain with the mobile team.

| Existing surface | Data available from Laravel | Integration boundary |
|---|---|---|
| [Agent Available and My orders](https://github.com/Greenwebb/ncw-agents/blob/feature/mobile-staging-api/src/features/home/AccountDashboard.js) | GET /agent/assignments returns offers and accepted work. Use actions for accept or decline. Selection is possible at assigned, when collect is allowed. | Acceptance alone does not start a stop. A counter collection can proceed without GPS. |
| [Driver Trips and Cargo](https://github.com/Greenwebb/nwc-driver/blob/feature/mobile-staging-api/src/features/home/AccountDashboard.js) | GET /driver/assignments returns items in dispatch order. Selection is possible at in_transit, when present is allowed. | Keep delivery lookup by shipment ID. Match shipmentId to the list and send the assignment id. The first list item is not automatically next. |
| [Driver local map](https://github.com/Greenwebb/nwc-driver/blob/feature/mobile-staging-api/src/features/home/DriverLocation.js) | A location.request event goes to the selecting login only. | Show my location remains private. The map currently keeps latitude and longitude only. For a requested share obtain a new fix with timestamp and accuracy after consent. Never forward the watch stream. |
| Agent Parcels and Truck handover, Driver Cargo | POST /{role}/assignments/{id}/scan checks the label. POST /{role}/assignments/{id}/actions commits the permitted action with revision and reference. | Keep collection, release, receipt and presentation explicit. Location never authorizes an action. |
| [Customer shipment detail](https://github.com/georgemunganga/new-world-cargo-mobile/blob/2630c583b5e6a7aa63f234e1f90d796d25aafa2e/docs/dashboard-integration.md) | GET /customer/dashboard returns locationAssignments candidates. Match by shipmentId. Use id for request and read. | Refresh when opening the detail or on a user refresh. Starting a stop does not send an unsolicited notification. Keep normal status visible with no location. |

## Request and restore

Base URL is https://staging.newworldcargo.com/api/v1/mobile. Send the app bearer token, X-NWC-Mobile-Client 1 and Accept application/json. Send POST bodies as application/json without query parameters. Customer writes also require the native X-CSRF-Token. Keep the existing staging Basic and staff session checks for the separate dispatch routes.

1. Fetch GET /{role}/assignments and GET /{role}/current-stop on foreground resume. Use agent or driver. Resolve the selection against the operator's own work. Paginate if necessary.
2. On explicit choice, POST /{role}/current-stop/start. Example values below are illustrative. Always copy id and revision from the chosen assignment.

~~~json
{"assignmentId":37,"revision":6}
~~~

Successful selection and GET use the same response shape.

~~~json
{
  "data": {
    "busy": false,
    "currentStop": {
      "sessionId": "4b9cc50a-c31e-478d-9433-60d59edfa53a",
      "assignmentId": 37,
      "revision": 6,
      "kind": "delivery",
      "expiresAt": 1798633800
    }
  }
}
~~~

3. Expiry is Unix seconds, 30 minutes from selection. A repeated start on the same login and revision returns the original session without extending it. A null currentStop with busy false is idle. A null currentStop with busy true means another login holds the selection. Do not silently take over. End on the original device, log out there or wait for expiry.
4. To skip, reroute or finish early, POST /{role}/current-stop/end with the sessionId from that selection. Clear any displayed point locally. A delayed end for an old ID cannot end a newer selection. Read the returned state before selecting another stop. Never replay a queued start after reconnect. Resolve an uncertain response with GET first.
5. Collection or presentation changes the assignment revision and closes access automatically. Logout, expiry, loss of grant, invalid dispatch and change of position also block access. A stopped and restarted selection cannot read the previous selection's reply. Use the existing shipment actions to continue the workflow.

## Handling a request

Open the existing role socket. Match location.request to the selected assignment and discard expired prompts. Require explicit permission to share once with the indicated audience. Use a foreground fix after consent. For Expo use the fix timestamp converted from milliseconds to whole Unix seconds and coords.accuracy in metres. The backend accepts capture time from the request second through the current server second, age under 20 seconds, and accuracy above zero through 100 metres. Device clocks must be synchronized. These client-reported fields cannot prove physical presence. These are pilot limits. Never substitute the upload time, invent accuracy or send a cached point. If unavailable, decline. The server rounds accepted coordinates to three decimal places. Show an approximate point only.

POST /{role}/assignments/{id}/location/reply using the requestId from the socket. Example payloads follow.

~~~json
{"requestId":"6396a68a-7574-4444-b205-1909004ee641","decision":"share","foreground":true,"consent":true,"latitude":-15.4001,"longitude":28.2901,"capturedAt":1798632010,"accuracyMeters":18}
~~~

~~~json
{"requestId":"6396a68a-7574-4444-b205-1909004ee641","decision":"decline"}
~~~

One prompt per assignment per audience per minute. A prompt expires within 45 seconds or sooner at stop expiry. Only the requesting login can redeem the sealed response once. A phone that is disconnected or in the background might miss the prompt. No response means location unavailable. Do not poll, infer offline status or store positions in activity logs.

| Response | Recommended handling |
|---|---|
| 401 or 403 | Clear sensitive state and recheck login and permissions. |
| 404 or 409 | Reload assignments and current stop. Check for another device before retrying. |
| 410 | Discard the expired or consumed request. |
| 415 or 422 | Check JSON, revision, fix time and accuracy. Never resubmit the same stale sample. |
| 429 or 503 | Back off and continue normal shipment work. Shared network rate limits still apply. |

## Field checklist and scope

Test with two customers on the same vehicle. While A is selected, B sees shipment status only. End A, select B and verify that an old A envelope is rejected. Test two logins, denied permission, loss of signal and a scan with no stop. Check the visible point disappears on expiry, background and account change. Report the app build, screen, role, action, HTTP status and an anonymized response shape when a field is missing. Exclude credentials, GPS, real shipment identifiers and customer details.

The server supplies a text address when available and navigationVerified remains false. There is no verified target centre or radius. Do not infer a geofence from the address or use the operator's phone position as a destination. A future verified pickup or delivery boundary could prompt the existing scan. It must never complete one. Continuous GPS, background sharing, route history and automatic arrival are outside this contract.
