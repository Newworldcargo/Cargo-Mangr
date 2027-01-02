# Staging dispatch and collection planning

The service uses [Greenwebb matching-engine v0.18 with bounded road pairs · b1378358](https://github.com/Greenwebb/matching-engine/tree/b1378358380ba5351194008b92456c6da3a803a8) with the upstream go.mod and go.sum. Build outside the Laravel tree. On this host the tested toolchain is Go 1.25.14 linux/amd64.

```sh
git checkout --detach b1378358380ba5351194008b92456c6da3a803a8
go mod download && go mod verify
CGO_ENABLED=0 go test -mod=readonly -p 1 ./...
CGO_ENABLED=0 go build -buildvcs=false -mod=readonly -trimpath -ldflags="-s -w" -o matching-engine .
```

## Central Lusaka pilot · 31 December 2026

The [road pilot and integration checks](ROAD-PILOT.md) cover historical travel times, offline GPS matching and directed routes. The Go service loads the shared central Lusaka extract with separate history per tenant. All 30 directed road queries pass on the staging build from integration/nwc-v018-road-pairs. The staging quote provider is Google. Local advance pricing, automatic dispatch and road-based ranking remain off outside rehearsals.

## v0.18 upgrade

The NWC build includes upstream [102f93fd](https://github.com/Greenwebb/matching-engine/commit/102f93fdf3cbe7904c1112131eb403300e6a82a2) plus bounded road searches for route quotes, dispatch feasibility, fleet legs and GPS delay estimates. The isolated engine checks passed on a snapshot before replacing the staging binary. The original staging database was backed up offline and verified. Both staging tenants remain in trial mode.

Follow the [v0.18 recovery guide](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/docs/STABILISATION.md) before any production rollout. Enrolment is one-way. Confirm the installation ID, allowed tenants, trusted backup, recovery checkpoints and compatible webhook receiver before production adoption. Do not enrol the staging trial file for production or downgrade an enrolled database.

The Laravel fleet preview recognizes OFF_MAP, AMBIGUOUS_ROAD and NO_ROAD_PATH only on road-enabled plans. They leave the order unassigned. SEARCH_LIMIT_REACHED must still stop the plan. The rehearsal includes an off-map destination. No depot recovery authority or shared resource pool was granted by this upgrade.

## Install the tested build

From the backend checkout, install as root with the path to the tested binary in MATCH_BINARY. Provision only on first installation. The setup refuses to replace existing credentials.

```sh
install -D -m 755 "$MATCH_BINARY" /usr/local/lib/nwc-staging/matching/matching-engine
python3 deploy/matching/provision.py
python3 deploy/matching/enable-rehearsal.py
install -m 644 deploy/matching/nwc-staging-matching.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now nwc-staging-matching
curl --fail http://127.0.0.1:9087/readyz
```

Only loopback is bound. Never add a public reverse proxy. The service runs under a separate dynamic user and holds a single local bbolt writer. Private state and three daily backup slots live under /var/lib/nwc-staging-matching. Local copies do not cover host loss. Follow the [upstream maintenance runbook](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/docs/RESILIENCE.md) before restoration or retention changes. Monitor disk usage, service restarts and memory. Admission settings are limits, not measured capacity.

The systemd manager loads a private credential copy at startup. Rotate the matching client and principal files together and restart the service. Separate rehearsal and staging tenants use different keys. The staging tenant cannot publish dispatches or change custody in Go. Only the isolated rehearsal tenant has execution credentials. To stop the pilot disable the Laravel integration first, then stop the unit. Preserve the state directory and credentials. Do not start a second writer.

## Laravel operator interface

On staging only, set NWC_MATCHING_ENABLED=true after installing the service. Laravel reads the matching tenant file from /etc/nwc-staging-matching. No keys belong in the repository or mobile builds. Use a trusted backend caller or the staging service account. The same operations are available on Modules/Cargo/Services/Mobile/CollectionPlanner.php.

```sh
php artisan nwc:matching ready
php artisan nwc:matching observe --key="$frame_id" < verified-trucks.json
php artisan nwc:matching shift --key="$approval_id" < approved-shift.json
php artisan nwc:matching roster --id="$driver_id"
php artisan nwc:matching plan --key="$round_id" < approved-round.json
php artisan nwc:matching route --id="$route_id"
```

Use the [NWC request format](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/NWC.md) and [shift schema](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/DISPATCH.md). The operator supplies verified inputs. Never pipe a raw mobile request into a command.

- Observe accepts a JSON array of 1–32 approved resources, 16 KiB maximum. Use opaque id and vehicle values, capability nwc_truck, verified and online booleans, capacity_g, consented position with lat and lon and observed_at in UTC. Send on authorized updates only. Stale observations cannot win. Stop sending when consent ends. Do not copy continuous customer or operator location history.
- Shift requires rider, vehicle, version (zero initially), until, evidence_ref and approved equipment (volume_l, aperture_mm, helpers). Read the current roster version before updating. Set until to null to end a shift. Only use approved employees and equipment at the pilot facility.
- Plan takes one office, depot, radius_m, start_at, return_by, travel_s and visits. Supply a validated directed travel matrix and authorized parcels held by each Agent. The engine chooses sequence, checks combined load and time windows, and selects an eligible truck. Exit 2 means a blocked draft. Exit 1 means a failed request. Neither is an assignment. A successful draft is advisory and does not reserve anything.
- Use one stable opaque command ID per decision. On timeout, retry only the same payload and key. Never reuse a key with changed facts. On overload wait and back off. No automatic fallback dispatch. Refresh an observation using its actual timestamp. The engine rejects older frames.
- Run python3 /path/to/deploy/matching/rehearse.py from the staging Laravel root to exercise a separate test tenant. The check creates isolated test observations, a shift and drafts, exercises replay, and closes the shift. No Laravel shipment, customer, payment or custody entry changes.

Disable NWC_MATCHING_ENABLED and refresh cached configuration if used to stop new calls. The service retains the last recorded positions and route drafts in local storage and snapshots. Approve an appropriate data lifecycle before onboarding personal location data. Use a verified depot check-in for planning only with consent. The standing service is independent of the Laravel scheduler and does not poll phones.

## Staging network and verification

The Laravel service account has an outbound deny rule. On this VPS the persistent /etc/nwc-staging.nft rules include the following exception ahead of that deny. Check the current UID with `id -u nwc-staging` before provisioning another host. Do not duplicate the rule or flush the host firewall.

```nft
insert rule inet nwc_stage output meta skuid 997 oifname "lo" ip daddr 127.0.0.1 tcp dport 9087 accept
```

Validate with `nft -c -f /etc/nwc-staging.nft`. Apply only the scoped change. Remove that exception when retiring the service. Run these checks from /srv/nwc-staging/app after deployment or credential rotation.

```sh
runuser -u nwc-staging -- php8.3 artisan nwc:matching ready
runuser -u nwc-staging -- python3 scripts/rehearse-matching.py
```

Install deploy/matching/rehearse.py as scripts/rehearse-matching.py in the staging release. Readiness checks Go health and authenticated staging route lookup without writes. Rehearsal exercises writes with separate credentials. Neither proves real fleet availability. The integration is invoked through the backend service or Artisan. No automatic dispatch trigger runs on booking or GPS updates. The generic dispatch.delivery profile supports NWC without a business-specific adapter.

## Upgrading an existing 0.9 or 0.10 installation

Build the pinned commit above. Back up the installed executable and principals.json privately. Stop only nwc-staging-matching and copy the closed engine.db with its original ownership and mode. Confirm plans.read on each planner principal. Back up nwc_rehearsal.json privately and run enable-rehearsal.py once if the three rehearsal principals are absent. Keep the staging credentials unchanged. Install the tested binary and restart. Run readiness and both rehearsals before enabling any new workflow. If startup fails, stop the unit, restore the previous executable and principals and assess database compatibility before restarting. Never overwrite newer decisions with a snapshot.

## Local team matching

Go ranks two independent dispatch.delivery legs. The customer pickup goes to the approved branch handoff with an Agent. A Driver takes the parcel from that handoff to the recipient. The current mobile workflow requires both operators to accept before pickup. The handoff is a configured physical meeting point for this branch. Leave branches with variable meeting points disabled.

1. Enable NWC_MATCHING_ENABLED, NWC_MATCHING_AUTO and NWC_MATCHING_MOBILE_CHECKINS on staging. Set NWC_MATCHING_HUBS to a JSON object keyed by branch ID with numeric lat and lon for each handoff. Every branch uses the same rules. The branch hub and both booking pins must be inside the local service area. Two-person assignments remain branch-specific. See the direct rider exception below. Confirm the exact handoff point before sending real operators. NWC_MATCHING_RADIUS_M defaults to 5000 and supports 1 through 10000. Use the same private cache for CLI and HTTP workers. Restart the nwc-staging-match-worker after changes.
2. Set NWC_MATCHING_FLEET to a JSON object keyed by current mobile access event ID. Each entry requires a dedicated vehicle reference (vehicle) and verified integer carrying capacity in grams (capacity_g). Use distinct approved Agent and Driver accounts in the same branch with approved terms. Both must be online. Each app reads GET /api/v1/mobile/{role}/matching/capability, obtains foreground consent, then uses POST matching/consent/start, matching/check-in and matching/consent/end under that role. The server verifies the device and supplies the equipment. Observations expire after 60 seconds. Going offline invalidates the availability revision. Stop refreshing when consent ends. The trusted CLI feed is separate and disabled for mobile-only matching.
3. Send an approved local booking to Dispatch without picking a driver. When issuing the invoice, verify the displayed load. Automatic dispatch is checked by default for eligible weighed bookings. Clear the checkbox for manual handling (auto_dispatch=0). Except for eligible direct rider invoices with payment on arrival, unpaid approvals stay in `awaiting_payment` without a polling job. Verified Lipila settlement starts one 15-minute search on the database queue `nwc-matching`. Already paid approvals start immediately. The worker retries every 30 seconds and rechecks authorization, payment and consent. Cancelling an approval before payment prevents the search. If settlement succeeds but activation fails, cancel the pending search and queue it again from Dispatch. If the weight is missing, verify it manually and use **Auto-match for 15 minutes**. When already paid, **Match and send offer** can run an immediate search. Laravel requests POST /v1/plans twice in offer mode using role and branch capabilities.
4. Laravel locks the shipment, rechecks payment, revision, branch, access, availability, float, distinct operators and existing work, assigns the captain and creates a single 15-minute mobile offer atomically. The audit event is shipment_team_match. The existing Agent and Driver acceptance, scan, payment, custody, incident and Customer confirmation contracts remain in effect. There are no new mobile endpoints. A declined or expired offer returns to staff for review. Existing jobs, manually assigned captains, international shipments and missions stay outside this action.
5. On shortage, incomplete search or network failure, refresh before retrying or use manual dispatch. The integration does not create engine demands or employee_auto reservations. Those would compete with Laravel acceptance and expiration. Live rerouting and truck custody transfers run in the [isolated truck rehearsal](#truck-workflows) pending reconciliation with host evidence.

~~~sh
runuser -u nwc-staging -- php8.3 artisan nwc:matching courier < verified-check-in.json
~~~

### Verification

Run the staging rehearsal above for both collection and generic delivery smoke checks. In an isolated Laravel test checkout with SQLite in memory, a disposable Redis and access to the private rehearsal credentials, run the three test classes CollectionPlannerTest, ShipmentDispatchTest and MobileOperationsTest. To exercise the real Go client in the automatic team case use the command below. The test only forwards loopback requests for the rehearsal tenant. External payment and notification transports stay simulated.

~~~sh
NWC_GO_REHEARSAL=1 vendor/bin/phpunit --filter 'automatic team'
~~~

Physical device acceptance still requires an authorized branch, fresh check-ins and verification of the handoff in the field. The rehearsal is independent of these inputs.

## Truck workflows

### Staging controls

From Dispatch, open Mobile delivery on a paid, approved, unassigned local booking. **Check truck availability** sends a read-only request to Go. The operator confirms the weight in grams. Booking addresses and pins must still match the accepted booking. Only manage-dispatch staff with shipment access can check. The result is a snapshot of candidates by leg. Neither a reservation nor an assignment is made. Leave the existing mobile offer flow in charge of its own work.

The staging fleet feed uses observe with capability `truck_BRANCHID` where BRANCHID is the numeric branch ID. Each dedicated truck needs a verified recent position, vehicle reference, capacity and a matching authorized equipment shift. Keep one stable resource ID per driver. The existing `nwc_truck` pool serves separately managed collection rounds. Do not duplicate identities across pools. NWC_MATCHING_HUBS and NWC_MATCHING_WAREHOUSES are separate JSON maps of branch IDs to approved lat/lon points. Only serviceable pins are accepted. Leave absent points unconfigured. A candidate for the second leg can change before handoff.

| Journey | Preview scenario | Required approved pins |
| --- | --- | --- |
| Customer → truck → customer | customer_customer | pickup, destination |
| Customer → truck → warehouse | customer_warehouse | pickup, warehouse |
| Warehouse → truck → customer | warehouse_customer | warehouse, destination |
| Customer → agent → truck → warehouse | customer_agent_warehouse | pickup, agent, warehouse |
| Agent → truck → customer | agent_customer | agent, destination |
| Agents → truck → warehouse | plan | depot, visits and directed travel times |
| Multiple pickups and recipients | multi | depot, unique stops and directed travel times |

For the first five, the private Artisan preview command takes scenario, reference, branch, mass_g and the required lat/lon objects on stdin. The staff action derives these from Laravel. No phone, name or address text belongs in an engine request. Warehouse availability does not establish warehouse custody.

### Rehearsal and mobile integration

Run from the staging app directory after copying deploy/matching/truck-rehearsal.php into scripts. The check creates isolated test fleet observations, closes its shifts and exercises the running Go process. It never uses real shipments. Keep customer payment, approvals, notifications, operational roles and evidentiary records in Laravel.

~~~sh
runuser -u nwc-staging -- php8.3 scripts/truck-rehearsal.php
~~~

Only nwc_rehearsal can run the following execution commands with `php artisan nwc:matching ACTION --rehearsal`. Add --key for each write and supply the approved JSON on stdin. Always retry a timeout with the same key and payload. Read back current state before starting another operation. Never retry a prior offer after the version has changed.

* **begin** accepts the preview input. Go selects a truck with employee_auto or issues an agent offer. Read current state with **leg** and --id. Use **leg-action** with --id and --operation for accept, decline, pickup, deliver, cancel or return. Include rider, version, evidence_ref and offer_id when responding. A linked truck leg needs a second begin with the original manifest and --id of the completed first leg. The original origin, handoff, load, branch and warehouse must match.
* **multi** submits a draft using the [multi-stop schema](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/docs/MULTISTOP.md). **multi-publish** selects and claims atomically with evidence_ref. Each parcel needs exactly one pickup and one delivery stop. The host groups 2–12 stops and 1–100 parcels per truck, with requests up to 16 KiB. Each stop has a service window. The host supplies the directed matrix and a departure point. Split oversized work explicitly. Go enforces capacity after each stop. A temporary zero load between stops does not release the vehicle.
* **round-action** takes the route --id, --operation, version, driver and evidence_ref. Publish a reviewed draft, then ack as the assigned driver. Use handover for agent rounds or stop for multi-stop exchanges. Stop requires real scans in both delivered and picked_up lists, stop_id, party, position and condition. Planned instructions never count as scan evidence. The driver-facing summary omits GPS, party and parcel references. Retain the approved manifest privately. A missing scan, stale version or damaged package needs investigation before continuing.
* A reroute takes the current position and updated travel_s. Keep the current sequence until the driver acknowledges the pending version. After breakdown, transfer requires fresh positions for both trucks, a qualified replacement, all loaded references and separate release and acceptance proofs. Failed transfers leave the original route frozen. Transfer applies to loaded routes, not standalone demands.

The current Agent and Driver clients still use the existing two-operator mobile assignment contract. Never manufacture an Agent for a truck-only job. Before exposing engine-owned work to live devices, bind the job and route IDs to a single shipment writer, persist command receipts, authenticate the driver and receiving parties, verify scans and consent, reconcile events and replay failures, then verify physical devices. Do not copy rehearsal execution scopes to the staging tenant.

## Staging fleet preview and continuous optimisation

The staging pin includes fleet planning and [GPS delay detection](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/docs/GPS.md). Both planner principals need fleet.plan. No fleet publishing or optimisation permission is required for previews. Existing installations must add fleet.plan to the planner permissions in the protected registry, preserve all keys and restart the service after backing up its closed database. Do not rerun initial provisioning. Install fleet-rehearsal.php under scripts in the Laravel release and run php8.3 scripts/fleet-rehearsal.php as the Laravel account.

Use the [upstream fleet batch](https://github.com/Greenwebb/matching-engine/blob/59ff9182a55c2eea49b8411868dd42e94e0c77d8/docs/FLEET.md) with approved opaque identifiers, current times, consented equipment positions, assigned shifts and verified cargo measurements. Omit allow_partial and use_idle. Submit one verified branch at a time using truck_ followed by its numeric ID. Use nwc_truck for isolated scenarios. Supply calibrated speed_kph and optional directed legs. The engine estimates missing legs. These estimates do not change signed customer prices.

~~~sh
php8.3 artisan nwc:matching fleet-plan --rehearsal --key=preview_001 < approved-fleet.json
~~~

This private command calls POST /v1/routes/fleet/plan only. It accepts up to 512 KiB, 512 orders and 128 trucks. The existing commands keep their 16 KiB limit. Exit 0 means every input order is in a proposed route. Exit 2 reports explicit unassigned orders. Exit 1 indicates an input, transport or response failure. Never treat a preview as a reservation, assignment or proof of custody. The isolated staging rehearsal verified a shared destination, insufficient capacity and unchanged availability on a repeated preview. Laravel fixtures additionally check duplicate references, invalid stop order and unexpected reservations.

### Active routes

[Continuous optimisation](https://github.com/Greenwebb/matching-engine/blob/59ff9182a55c2eea49b8411868dd42e94e0c77d8/docs/CONTINUOUS.md) is a separate write operation. The candidate does not grant fleet.publish or fleet.optimise. GPS fixes update availability only. The next integration needs these controls before writing to the engine.

1. Choose one writer for each shipment. Exclude active Laravel offers. Persist the exact request, branch, route versions, order references and idempotency key before sending a batch or delay. Limit route_ids to the verified operating scope.
2. On eligible order arrivals or delays, request optimisation with use_idle disabled initially. A 202 proposal temporarily reserves references. Keep executing the existing itinerary and notify the assigned driver. Re-read the current route and require driver approval within 60 seconds. Acknowledge the correct version with evidence. Read back before switching stops.
3. Reconcile superseding receipts, expiry, cancellation, discard and breakdown against current state before retrying released orders. A route change cannot replace a physical handover or alter payment. Escalate impossible windows to dispatch.

### GPS acceptance and limits

Keep MATCH_GPS_POLICIES unset on shared staging until the driver approval path is connected. The isolated test used a temporary tenant. The detector only applies to engine-owned collection rounds and multi-stop routes. A normal booking, standalone delivery, or customer map watch does not become an active fleet route. Do not repurpose availability samples as active journey updates.

During authorized service only, submit verified, time-stamped resource frames with the current shift, capacity and vehicle binding. Keep the driver's next destination fixed. The private Laravel route summary separates pending.gps_delay (stop_id, delay_s, next_leg_s) and pending.sequence from the executable sequence. After a driver decision refresh the current route and version. Missing fixes do not establish delay. Never infer parcel exchange from GPS.

On 31 December 2026 the upstream isolated GPS HTTP drill exercised 2,000 resources and 128 active trips. A first disk-backed setup overlapped a build and failed at initial acknowledgement with ACK_BLOCKED. The cause was not isolated. A smaller disk run and the full memory-backed run passed. The full disk repeat on the release build passed 14,000 observations, 128 approved revisions, 384 simulated deliveries and 512 exchanges. The GPS bulk p95 was 183.79 ms in that run. This excludes Laravel, device networks and the staging systemd limits. Retest under concurrent loads before selecting a production fleet size.

## Direct local riders

Staging can offer an approved local mobile booking with verified prepayment or an eligible arrival invoice to one Agent for the full pickup-to-destination journey. Apply the nullable driver migration before enabling this mode. The normal two-operator flow remains the default.

* Set a positive integer `rider_max_g` on the participating branch in `NWC_MATCHING_HUBS`. For example, 5000 permits up to 5 kg. The fleet entry for each approved Agent grant in `NWC_MATCHING_FLEET` must also have `direct` set to JSON true and sufficient `capacity_g`. Reload the matching worker after configuration changes. The icon field `map_class` is cosmetic.
* Only local bookings with no specific vehicle or a scooter request qualify. Van requests and heavier loads still use the branch handover. Use a separate Customer identity. By default the rider must be based at the pickup branch. The engine ranks the direct route in one dispatch.delivery request. Laravel rechecks payment, access, capacity, consent, availability, conflicts and wallet eligibility before offering. A search without an eligible rider waits for the next attempt.
* The existing Agent assignments API adds `deliveryMode=direct_rider` on direct jobs. Follow the returned actions and revision. Accept moves directly to assigned. Scan and collect to enter in_transit, start a new delivery stop with the current revision, then scan and present to enter awaiting_customer. The Customer confirms receipt as before. No release, driver acceptance, handover or driver commission applies. Decline and incident reporting remain available at the corresponding stages.
* Live location continues to require separate foreground consent. Reopen the current stop after pickup. Pickup sessions cannot share delivery updates. Only display directions from the current stop and its authorized booking pin.
* To stop new direct offers remove the branch limit and reload the worker. Review outstanding searches after a configuration change. Existing assignments retain their recorded custody mode. Keep the nullable columns and compatible readers for assignment history.


### Shared local service areas

To share direct riders between approved branches, set the same positive integer `rider_pool` in each hub entry, using a distinct ID outside the branch ID range. Configure `rider_max_g` at both branches. A rider must meet both limits and the fleet capacity. Go receives one pooled Agent capability and ranks check-ins using pickup proximity and the configured radius. Laravel checks the actual grant branch again before creating an offer. Drivers and handovers stay within the shipment branch.

After changing a pool, restart the matching worker and let the next consented check-in update Go. The shipment stays at the booking branch. Only the exact Agent grant selected for a direct assignment can read and act on that job across branches. Existing assignments remain accessible to that grant if pooling is later disabled. Staff access remains unchanged.

For an isolated end-to-end rehearsal, run `NWC_GO_REHEARSAL=1 vendor/bin/phpunit --filter 'pooled rider'` with the test database and rehearsal credentials. Payment is simulated. The Agent should refresh assignments on the private socket refresh event and follow the existing direct rider action sequence.

### Linked Customer checkout on staging

An enrolled linked Customer session can review and pay its own accepted local booking invoice using the normal mobile money endpoints. The server requires the linked device, matching client and shipment, normal mobile checkout review and CSRF validation. A staff login alone does not qualify. No web role or dispatch permission transfers to the mobile session. The matching job verifies the exact linked client and a current Customer credential before offering a shipment to a rider.

The private socket sends a refresh signal after an offer commits. Fetch Agent assignments and ring only on a newly received, unexpired `agent_offer`. An active check-in or a marker on the Customer map does not mean an offer exists.

### Local rider payment on arrival

Apply the local_rider_fares migration before updating staging workers. In Shipment settings → Fees → Mobile Pricing → Local Delivery, a non-impersonating administrator can select the policy and NWC percentage. The fallback is NWC_RIDER_PAYMENT=prepaid. Setting it to app_arrival permits dispatch before verified in-app payment. The arrival option also permits eligible external riders to collect directly. The default NWC share is 20%, rounded to the nearest ngwee. The invoice freezes the policy and rate. Older invoices, other services and truck delivery retain their existing rules. A staff-approved amount and weight are still required.

* Agent apps should read floatQuote on the offer. For a positive feeMinor send float with termsId and feeMinor on acceptance. This reserves the platform share until delivery or release. The existing minimum and availability requirements still apply.
* Read payment on accepted Agent assignment items and on Customer dashboard awaitingConfirmation items. The object contains invoiceId, amountMinor (integer ngwee), currency, status, method and riderMethods. Treat missing payment as the existing workflow. Refresh before accepting money. Only offer the listed riderMethods. Internal and unconfigured riders have no direct collection option.
* For app payment, use the existing Customer checkout and omit collection from both actions. A due invoice blocks final confirmation until the provider verifies payment. For external riders, delivery releases the reserve and credits the net amount as pending commission. No automatic payout occurs.
* For direct payment, verify receipt of funds first. Send the exact method and full fare with the Agent presentation. Manual transfers use airtel, mtn or zamtel. Cash uses cash_payment. These are offline receipts. Never call online checkout for a transfer made to the rider.

Example Agent POST /api/v1/mobile/agent/assignments/{id}/actions for ZMW 100

    {"action":"present","reference":"AWB123","revision":3,"collection":{"method":"cash_payment","amountMinor":10000}}

When status is confirm_collection, display the amount and method. Ask the customer to confirm both physical receipt and the payment made. Use the current assignment revision and any required parcel counts.

Example Customer POST /api/v1/mobile/customer/assignments/{id}/confirm

    {"received":true,"revision":4,"collection":{"method":"cash_payment","amountMinor":10000}}

An identical retry returns the original result. On 409 refresh the assignment and payment status before proceeding. A dispute pauses settlement. Dispatch must document reconciliation before authorizing a return. A direct collection blocks a second checkout and requires manual refund reconciliation. On successful confirmation the rider keeps the gross received and the wallet posts only NWC’s share as a debit. At 20%, the rider who received ZMW 100 retains ZMW 80 after the ZMW 20 float debit. The financial overview excludes the rider-held gross from NWC contribution.

Run the MobileOperationsTest datasets matching "arrival " with isolated SQLite and Redis. To exercise the local Go rehearsal tenant use NWC_GO_REHEARSAL=1 and the "arrival cash_payment" filter. The provider response is simulated. Device acceptance must cover both payment paths before rollout.
