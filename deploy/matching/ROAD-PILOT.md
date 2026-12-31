# Central Lusaka road routing pilot

The [v0.17 routing API](https://github.com/Greenwebb/matching-engine/blob/104d8e6ba3d4926b43f4643e659d37a225a9251a/docs/ROUTING.md) runs inside the existing private Go process. Laravel verifies grants, availability, float, payment, custody, branch scope and current shipment state. Go computes paths, ranks drivers and plans fleets. GPS stays subject to the existing consent and service windows. This integration does not start a location poller.

## Staging findings · 31 December 2026

The staged engine is pinned at 104d8e6b. Laravel defaults remain unchanged. Road flags were enabled within the rehearsal process only. The map contains 26,086 nodes and 5,300 highway ways. The service reported about 16 MiB after the coverage checks. This is a sample, not a capacity limit.

Run `php scripts/road-rehearsal.php --coverage` after installing the script. It checks all 30 directed pairs without Google or assignments. It exits unsuccessfully if any search is incomplete. The current snapshot reproduced 26 successful routes, four incomplete searches and correct OFF_MAP rejection. The isolated sequential sample took 9.4 ms median and 18.4 ms p95 on loopback. No throughput was measured.

| Public road points | Go metres / seconds | Google metres / seconds |
| --- | ---: | ---: |
| Church → Benakale | 2775 / 334 | 2699 / 402 |
| Benakale → Church | 2630 / 316 | 3805 / 473 |
| Benakale → Kasiba | 2463 / 296 | 2770 / 367 |

Go used 30 km/h before historical calibration. Google used DRIVE with TRAFFIC_UNAWARE. These are predictions. Review the return trip on the ground before using it for pricing. The distance differs by 1,175 metres, about 31% of the Google route. Check access, permitted turns and each snapped side of the road.

### Reproduction for the engine developer

Use the numbered points in [road-rehearsal.php](road-rehearsal.php). The failures are Thabo Mbeki → Church (4→0), Thabo Mbeki → Los Angeles (4→5), Los Angeles → Kasiba (5→2) and Los Angeles → Thabo Mbeki (5→4). In an isolated Go test loading the same graph with no weights, call graph.To(destination,30,nil,&budget) with budget 64000 followed by search.From(origin,true). All four failures reached 16,000 labels in internal/osm/route.go before the edge budget. They inspected 35,236, 35,310, 35,358 and 35,203 incident edges respectively. Keep the guard. Evaluate a bounded point-to-point search for individual routes separately from reverse many-candidate pickup ranking. Check memory and correctness on these same pairs before release.

The Laravel probe rejected 4→0 with fallback off. With fallback explicitly enabled for that process Google returned 5,675 m and 730 s. No customer prices were changed. Agent and Driver road ranking and the road fleet preview passed. The existing truck rehearsal also passed rerouting, replacement, six-agent collection and twelve-stop custody checks. These used rehearsal records. Physical devices and real journey timing remain open.

## Reproduce the staging build

Use the [pinned build](README.md) and an isolated working directory. Download a current [Zambia PBF](https://download.geofabrik.de/africa/zambia.html), verify the publisher's checksum and record its date. The staging sample used the 2026-12-30 snapshot. Keep the PBF, generated XML, credentials and database out of Git. The map is © [OpenStreetMap contributors](https://www.openstreetmap.org/copyright).

1. With python3-pyosmium installed, run `OSMIUM_POOL_THREADS=1 python3 deploy/matching/extract-lusaka.py zambia.osm.pbf central.osm`. Two streaming passes retain complete highway ways with a node inside 28.26–28.34 E and 15.38–15.44 S. This covers part of central Lusaka. A point within the rectangle can still be far from a usable mapped road. Reject a partial XML file if the process fails.
2. On a private test port use disposable credentials, an independent MATCH_DB and the settings in roads.conf with the test map path. Verify readiness, directed routes, a disconnected or out-of-coverage point, memory and latency. Do not open the running service's database from another process.
3. Before replacement, drain work and back up the current binary, credential directory, service drop-ins and a consistent database snapshot. Install the XML as a read-only file at /usr/local/share/nwc-staging-matching/central.osm. Run `python3 deploy/matching/provision-travel.py` as root. It adds a separate travel.read key per tenant. It grants no import, payment or dispatch authority. Install roads.conf under /etc/systemd/system/nwc-staging-matching.service.d/, replace the binary atomically, reload systemd and restart only the NWC staging matching service. Restart the matching queue worker after a Laravel configuration change.
4. Check `php artisan nwc:matching ready` in the staging app. Copy deploy/matching/road-rehearsal.php into scripts and run `php scripts/road-rehearsal.php` as the application account from the Laravel directory. It submits fixed public points, short-lived test resources and a fleet preview in rehearsal. The quote check uses the staging read principal. Add `--compare-google` only for three potentially billable Google comparisons. No invoice or assignment is created.
5. For Docker, mount the same immutable map read-only, inject the two JSON variables from roads.conf and keep the single writer on its own persistent volume. Laravel currently calls loopback. A separate network namespace needs private connectivity changes before container rollout.

## Independent switches

| Setting | Effect |
| --- | --- |
| NWC_ROAD_ROUTING=go | Route eligible local advance quotes through Go with the local_quote capability. Keep accepted amounts fixed. Other service types retain their pricing rules. |
| NWC_ROAD_GOOGLE_FALLBACK=true | Permit Google when a point is off-map or ambiguous, the service is unreachable or a search exhausts its budget. Legacy explicit matrix requests still need Google. No automatic straight-line fallback. |
| NWC_MATCHING_ROAD_DEMAND=true | Enable road ETA for both courier legs and truck demand. Reject incomplete searches and unexpected modes. Existing authorizations remain mandatory. |
| NWC_MATCHING_ROAD_FLEET=true | Request directed road legs for fleet previews. Supplied legs take precedence. Review unassigned orders. |
| NWC_MATCHING_ROAD_SPEED_KPH | Integer 1–150, default 30. A starting estimate for quotes and pickup ranking. Fleets provide their own validated speed. |

These switches do not enable advance pricing or automatic dispatch. Configure the hub, qualified operators, capacity and approved vehicle records independently. Test distinct Agent and Driver accounts before allowing assignments. The assignment API still returns the current operator contract. Real-time transitions and driver acknowledgment remain authoritative for custody.

## Mobile contract and operating limits

Keep sending latitude and longitude as documented in [local booking](../routing/README.md). For distanceSource=osm_road display distanceAttribution with the result, including in exports. Show returned ZMW totals without recoding them as USD. Geometry and engine tokens remain private. Show ROUTE_UNAVAILABLE for an unverified route. Never turn a failed lookup into a free trip. Keep the original signed quote and its pins.

The motor-road graph snaps within 30 metres and excludes the gap to a mapped point. It cannot certify truck clearance, turn restrictions, closures or current traffic. Compare detours and one-way streets with drivers. History is scoped by tenant, direction, time and capability. Quotes use a distinct capability and do not inherit branch driver history. Verified trips need at least three samples for learned timing. Each tenant has a 4,096-segment budget and a 56-day history window. Neither the per-tenant limit nor the engine's history window defines deletion of raw observations. Review observation retention separately.

For rollback disable the new demand and fleet fields, restore the previous quote provider and let pending work finish. Turn off the road policy only after the pending work clears. Restore the prior service settings, keys and binary together if needed, verify database compatibility and recheck readiness. Never restore an old snapshot over later custody changes.
