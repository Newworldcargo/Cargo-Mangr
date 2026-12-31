# Local booking distance and automatic team offers

## Mobile integration

1. Customer sends the map pins as pickup.latitude, pickup.longitude, destination.latitude and destination.longitude to POST /api/v1/bookings/quote. Supply cargo items with per-unit weight in kg and quantity. Total weight includes quantity. Send the actual service, schedule, vehicle and handling. Any distanceKm from the device is an estimate. Laravel calculates a priced quote from the configured tariff. For a manually priced service show the staff-review state. A zero pending amount is never a free delivery.
2. Display the returned currency, formattedTotal, distanceSource, distanceKm and estimatedDurationMinutes. For Google, duration is driving time for the direct trip. It excludes waiting, handling, a later handoff and any detour. The accepted quote does not change when the dispatcher changes routes. The Customer staging revision 601c137 has two USD-only checks in src/infrastructure/laravel/booking-pricing.ts. Update normalizeQuote and requireReviewedQuote to support the actual local ZMW currency before device acceptance. Do not relabel or convert a signed amount.
3. Save the original request, quotePayload, quoteSignature and quoteSource=server under pricing in the draft. Copy the same pins into form.pickupLatitude, form.pickupLongitude, form.destinationLatitude and form.destinationLongitude. Keep schedule, cargo, vehicle and handling consistent. Submit by the existing draft ID. Refresh on QUOTE_REQUIRED. On ROUTE_UNAVAILABLE or TOO_MANY_QUOTES wait and retry. Never substitute client pricing. Existing intercity, import and offline billing policies remain separate.
4. An approved Agent or Driver first sets availability with the existing PUT. At an authorized service check-in, use POST /api/v1/mobile/{role}/matching/check-in with a role bearer token, JSON, no query string, the current availability revision and a foreground fix. The example uses a placeholder for Unix seconds. Replace it at capture time. Do not refresh stale samples by rewriting their timestamps.

~~~json
{"revision":1,"latitude":-15.38,"longitude":28.31,"capturedAt":0,"accuracyMeters":8,"consent":true,"foreground":true}
~~~

Successful responses contain data.accepted and data.expiresAt. A fix expires 60 seconds after capture. Only send another while actively available, consenting and in the foreground. Stop on logout, role change, background or withdrawal. Going offline changes the availability revision and invalidates the previous check-in for offers. The server rejects stale, future or imprecise fixes, unsolicited vehicle data and unapproved grants. Refresh the availability revision on 409. This is separate from sharing an active delivery location with a customer. The matching engine persists its latest observations beyond their eligibility window. Approve retention and consent policies before real check-ins.

## Server routing

For local advance pricing, Laravel requests [Google Compute Routes](https://developers.google.com/maps/documentation/routes/compute_route_directions) with the two pins, DRIVE and TRAFFIC_UNAWARE. The charge uses road metres divided by 1000, the existing per-km rate, weight and configured adjustments. Rates and advance pricing are managed in the existing mobile pricing settings. Use a separate [server-side key](https://developers.google.com/maps/api-security-best-practices) restricted to the Routes API and this server's outbound IP. Set provider quotas and alerts. Each customer can issue ten road quote attempts per minute. Manual pricing issues no Google call.

For approved multi-stop plans, run the following command as the Laravel account with the original depot and stops or visits in input order. Omit travel_s from the input. The output supplies travel_s to the existing plan or multi command. Save the exact approved planning input for a safe retry. Recompute only for a new decision. The [matrix API](https://developers.google.com/maps/documentation/routes/compute_route_matrix) bills by element, so thirteen points can require 169 elements. Missing or unreachable pairs block the plan. No price calculation runs in Go. Nearby operator ranking uses proximity and eligibility without a Google request per GPS update.

~~~sh
php8.3 artisan nwc:matching matrix < approved-points.json
~~~

## Staging setup

The staging app runs with outbound traffic restricted. Install deploy/routing/nwc-staging-routes.conf in /etc/nginx/conf.d after creating /etc/nwc-staging-routing as root:nwc-staging mode 0750. Set NWC_ROUTES_SOCKET=/etc/nwc-staging-routing/routes.sock. Only two POST operations are proxied over verified HTTPS. The socket is private and the proxy has no public listener. Validate and reload Nginx. Install the key separately as /etc/nwc-staging-routing/google-routes.key, root:nwc-staging mode 0640, one line. Keep it out of Git and mobile bundles.

Set NWC_ROAD_ROUTING=google only after the key is available. The default straight_line preserves the earlier distance approximation for priced requests. Once Google is selected a provider failure returns 503 without creating a quote. Refresh cached configuration and restart the dedicated worker after configuration changes. Verify a known route with an approved test account and verify the configured tariff and ZMW support before enabling local advance pricing.

## Dispatch

Configure the [branch handoff](../matching/README.md) and NWC_MATCHING_FLEET as a private JSON object keyed by current access grant ID. Each value contains vehicle (unique opaque fleet reference) and capacity_g (verified payload in grams). Reapprove on grant changes. Set NWC_MATCHING_AUTO=true for the approved pilot only. Never reuse a grant across roles. Install deploy/matching/nwc-staging-match-worker.service and enable the dedicated service. It consumes only the nwc-matching database queue.

After approval, queue the shipment without a captain, issue the local invoice and confirm the physical weight in Dispatch → Mobile delivery. **Auto-match for 15 minutes** authorizes just this shipment. A cancelled request, expired approval, changed itinerary, denied access, existing assignment or failed payment check cannot commit a new offer. The worker retries while waiting for payment or an eligible team. It contacts Go only after clearance. A direct match remains available after payment. Staff can cancel a pending search. Review unfilled shipments after the search window. Both operators still accept their own offer and retain all custody checks. Disabling automatic matching stops new offers and leaves accepted work intact.

### Production stabilisation note — compatible team selection (milestone 3A)

Automatic allocation remains off by default. The Laravel eligibility cache now binds mobile check-ins to the originating authenticated device, rechecks availability after the engine response, and expires at capture + 60 seconds. Logout/password changes invalidate device-backed observations when selecting an offer. A trusted CLI observation must map to approved fleet equipment. Waiting rounds request a fresh ranked preview; Laravel finds the first compatible distinct Agent–Driver pair within bounded lists (64 per role, 256 configured vehicle aliases), and rechecks occupancy and eligibility under the shipment and identity locks. An expired/unsuitable candidate is not an accepted offer. Preserve manual dispatch and resolve cross-workflow vehicle capacity rules before enabling automatic allocation.

Agent and Driver runtime consent/withdrawal is still a separate release blocker; the existing GPS map toggle is private, not a check-in. Never use raw customer route or device locations as test fixtures. Current check-in participation ends by expiry, logout, grant change or availability revision; explicit foreground revocation and renewal must be implemented and verified before the pilot. See [production stabilisation](../../docs/mobile-production-stabilisation.md#milestone-3a--g10-compatible-automatic-team-selection-1-january-2027-cat).
