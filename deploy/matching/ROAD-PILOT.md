# Central Lusaka road routing pilot

The [v0.18 routing API](https://github.com/Greenwebb/matching-engine/blob/b1378358380ba5351194008b92456c6da3a803a8/docs/ROUTING.md) runs inside the existing private Go process. Laravel verifies grants, availability, float, payment, custody, branch scope and current shipment state. Go computes paths, ranks drivers and plans fleets. GPS stays subject to the existing consent and service windows. This integration does not start a location poller.

## Staging findings · 31 December 2026

Staging uses [b1378358](https://github.com/Greenwebb/matching-engine/tree/b1378358380ba5351194008b92456c6da3a803a8) on integration/nwc-v018-road-pairs. Its code matches a878e404, followed by a documentation change. The graph contains 26,086 nodes and 5,300 highway ways. The staging process reported about 16 MiB after the checks. This is a sample, not a capacity limit.

Run `php scripts/road-rehearsal.php --coverage` after installing the script. It tests 30 directed pairs without Google or assignments. It exits unsuccessfully if any search is incomplete. All 30 pairs passed on staging and the off-map point was rejected. All 26 previously successful routes retained their exact returned metres and whole seconds. A separate local comparison against a full reverse search on this graph confirmed the same distances and times for all 30 pairs.

| Previously incomplete pair | Road metres | Driving seconds |
| --- | ---: | ---: |
| Thabo Mbeki → Church | 5411 | 650 |
| Thabo Mbeki → Los Angeles | 7201 | 865 |
| Los Angeles → Kasiba | 5090 | 611 |
| Los Angeles → Thabo Mbeki | 7048 | 846 |

### Pricing and dispatch

NWC_ROAD_ROUTING=google on staging selects Google for eligible local advance quotes. Existing accepted amounts stay fixed. Local advance pricing is still off. This setting does not bill customers or change manual or international pricing. The Go distance is available to dispatch independently. The following comparison used public points.

| Public road points | Go metres / seconds | Google metres / seconds |
| --- | ---: | ---: |
| Church → Benakale | 2775 / 334 | 2699 / 402 |
| Benakale → Church | 2630 / 316 | 3805 / 473 |
| Benakale → Kasiba | 2463 / 296 | 2770 / 367 |

Go used an initial speed of 30 km/h. Google's default Benakale → Church path uses a U-turn on Great East Road. A second Google path measures 2,925 m via Paseli Road. Go uses Chozi Road and Mwambeshi Road. These are distinct itineraries. The shortest route still needs local checks for permitted turns and vehicle access. Do not mix provider distances or silently recalculate a signed quote.

### Search limits and verification

On 104d8e6b the four searches reached 16,000 labels. The updated pair search runs from both ends, preserving the original 16,000 combined label limit, 64,000 edge checks and 2,048 output segments. It walks intermediate segments without allocating a search label where there is no turn choice. This also applies to fleet legs and shipment reachability. Candidate ranking still uses a shared reverse search. Incomplete searches continue to fail closed. The 30-pair result covers point-to-point routing only.

Agent and Driver ranking, fleet preview, replacement, rerouting and custody rehearsals passed. No operational assignment was published. Review permit restrictions and real timings before expanding coverage or switching pricing providers.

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
