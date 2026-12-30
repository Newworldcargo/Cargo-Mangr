# NWC mobile architecture and resilience review

**Decision for staging.** Keep one gateway, one durable event relay and one disposable location store. Keep live maps optional. Start field validation with one sender and one viewer, then ten pairs on a mix of networks. These are test sizes. Production sizing requires an end-to-end run on an isolated host with representative traffic. This review covers the NWC mobile backend, its handoffs to existing cargo operations and their shared infrastructure. It does not certify the entire ERP.

## System boundaries

1. **Identity and authorization.** An operator's mobile device and current role grant are distinct from an application login. Customers require an active native portal session, customer relationship and CSRF. Dispatch requires staff authentication, CSRF, permission, shipment and branch scope. Revalidate at every request. Never cache an authorization decision across HTTP requests.
2. **Business record.** Staff review, booking, shipment, ordered assignment, label scan, handover and recipient confirmation remain authoritative in Laravel and the relational database. A scan alone does not move custody. The revision and receipt protect repeated operations. Committed event rows feed a single retrying relay. REST activity cursors recover the business record even if a refresh is missed. Do not start a second relay against the same rows without atomic claims.
3. **Ephemeral state.** One person selects one eligible collection or delivery stop on one login. GPS belongs to the foreground app and is separately consented. Laravel admits ordered fixes to a private volatile store only during active demand. Maps recover the latest authorized snapshot through REST. Redis loss ends sharing. No location trail is required to complete a shipment.
4. **Delivery.** Nginx handles TLS and connection limits. PHP issues five-minute private tickets. Centrifugo sends device-specific signals. Clients cannot publish a location directly to another phone. Device logout or access changes can precede socket expiry, so always authorize REST reads again. Keep coordinates, credentials and envelopes out of diagnostics.

## SWOT

| Area | Finding | Decision |
|---|---|---|
| Strengths | A failed map cannot itself confirm delivery. Receipts, revision checks, durable dispatch events, independent role grants and audience selection limit the damage from retries or stale devices. | Preserve explicit custody operations and the one-time fallback. |
| Weaknesses | One shared host and five PHP workers put login, maps and operations in the same failure domain. The local file cache and Unix sockets bind this installation to one machine. | Limit time in optional calls, separate traffic budgets, watch worker queueing and move map traffic to an isolated pool if ordinary operations slow. |
| Opportunities | Repeated authorization lookups, synchronized ticket renewal and many maps watching the same route can multiply work. | Reuse validated data inside one request. Coalesce UI reads and renew with jitter. Batch a future dispatch overview instead of opening a connection per parcel. |
| Threats | Shared warehouse Wi-Fi, poor cellular links, memory pressure, stale grants, lost replies and correlated host loss can produce misleading status or block withdrawal. | Reserve separate exit budgets, expire points locally and on the server, keep stop changes fail-closed and rehearse restore before scale-out. |

## Measured baseline and corrections

The staging host had one logical CPU, 3,915 MiB RAM, about 1,291 MiB available and no swap at inspection. The NWC PHP pool starts on demand and caps at five children. The MariaDB buffer pool was 128 MiB with a 200-connection ceiling. Other workloads share the host. A snapshot of available memory is not a reservation. The gateway, relay and location service together used about 78 MiB in their cgroups at inspection. Their respective memory ceilings are 192, 160 and 96 MiB. Redis has a separate 32 MiB logical data cap with no eviction. Both pending relay counts were zero at inspection.

Read-only EXPLAIN checks on staging found indexed access for shipment-to-assignment lookup, pending event delivery and latest operator grant. Recheck with representative table sizes and skew before adding indexes. Zero queue depth on an idle host does not establish relay throughput.

| Evidence from isolated tests against baseline fe294ebb | Change and verification |
|---|---|
| With enough live traffic from one address, an operator ending sharing received 429 even though Redis exempts withdrawal. | Distinct outer allowances for end and unwatch. Saturating normal map traffic now blocks renewal while admitting both exits and ordinary work. Each allowance remains bounded. |
| Fifteen ticket requests from one IP consumed the ticket budget of other logged-in devices. | Keep 15/minute per authenticated mobile login plus a separate 60/minute edge limit per IP. A second device can get a ticket after the first reaches its allowance. Login and OTP limits are unchanged. |
| A representative Agent update issued 12 SQL statements and a native Customer snapshot issued 26. | Reuse the already validated grant and use one portal session resolution for live access and CSRF. The measured counts fell to 10 and 18. Coalesce last-used writes to once per minute for live reads. An occasional activity touch adds a statement. Revocation and invalid CSRF were tested. |
| A slow optional gateway publication could hold a PHP worker for three seconds per batch. | Use a 350 ms HTTP timeout per live batch and pause further optional signals for five seconds on failure. The timeout is a configured bound, not a measured latency. Concurrent requests already in flight can still wait. The durable relay retains its own retry and timeout. |

SQL counts came from DB::listen around successful requests in an already booted Laravel feature test using SQLite, disposable Redis and simulated HTTP publication. Figures are for the fixture roles. Real profile queries and network costs vary. One sender update plus one Customer snapshot now takes 28 statements versus 38 in the sample. No production throughput is inferred from this.

A separate [private Redis probe](../deploy/location/capacity-probe.php) executed start, watch, update and snapshot with a 512-byte placeholder for each pair. A sample run used 0.91 MB at startup, 1.19 MB with one pair, 1.30 MB with 50 and 2.29 MB with 500. With the memory limit deliberately lowered below current usage, a new start failed, end still deleted the active share and new starts recovered after restoring memory. The probe creates its own process and never reconfigures the running staging service. This does not measure PHP, TLS, broker fan-out or high concurrency.

## Demand model and limits

[Run the calculator](../deploy/location/traffic.py) with observed service times. For N operators, V distinct watchers per operator and T seconds between updates, writes/s = N/T when watched, snapshots/s = V × writes/s, and rewatch/s = N × V / 25. Without watchers, the pilot models a foreground opted-in sender renewing every 30 seconds with zero GPS writes. Add one ticket per socket every 300 seconds. A signed-in person who never opted in has no location heartbeat.

| Scenario | Concurrent sockets | Approx. HTTP requests/s | SQL/s for just updates and snapshots |
|---|---:|---:|---:|
| One pair at 15 seconds | 2 | 0.18 | 1.9 |
| Ten pairs at 15 seconds | 20 | 1.8 | 18.7 |
| 50 senders with no viewers | 50 | 1.83 | 0 |
| 50 pairs at 15 seconds | 100 | 9 | 93 |
| 50 senders, two viewers each, 5 seconds | 150 | 34.5 | 460 |
| 1,000 pairs at 15 seconds | 2,000 | 180 | 1,867 |

These are offered loads before ordinary traffic, retries, bursts, session touches and additional reads. The SQL column excludes other requests and uses the sample Customer cost for every viewer. The current proxy caps all upgraded connections at 150 per host, 40 per address, with five handshakes/s per address and burst 25. Even 75 pairs would fill every slot. On one shared address 20 pairs would use the entire IP socket allowance. A single dispatch user also has a 72/minute live allowance, so 12 concurrent maps at 15 seconds each can exceed it. The ceiling of 12 watchers per stop is independent of the number of stops a person can watch.

**Smallest footprint.** In a hypothetical half-core, two-worker pool, ten pairs at 1.8 requests/s and 500 ms worker time consume 45% of worker capacity before other activity. One worker would be at 90%. If Redis is unreachable or requests queue, disable optional maps first, retain the receipt and status flows, back off reconnects and avoid simultaneous polling. With no Redis the one-time exchange can still work through the gateway. With no gateway fall back to status and activity. With no database stop state changes and never show unconfirmed success.

**Scale-out.** Example assumptions of 20 ms CPU and 100 ms worker time per request put 34.5 requests/s at 69% of one core and 69% of five workers before database, staff and broker load. These costs are illustrative. Measure busy time and CPU separately. The existing two-node Docker gateway test covered 500 local refresh deliveries and a separate 100-client single-survivor test. It did not raise public limits. Adding both gateways on this host would leave a single machine, proxy and broker failure domain.

## Operating and release checks

- **At low capacity**, track PHP busy workers, queue depth, p95 shipment action latency, CPU, memory pressure, disk and inode usage. Escalate if four of five workers stay busy for five minutes or queues grow. Separate optional work before increasing worker counts. Measure peak resident memory per worker and MariaDB headroom first.
- **During a storm**, watch 429s by route and network, attempted versus successful ticket renewals, WebSocket opens and reconnect rate. Clients should add jitter, debounce change signals and respect Retry-After. The ordinary 60/minute API allowance can still be shared on a NAT. Even 40 devices reconciling every 30 seconds would exceed that budget. Prioritize user actions and avoid synchronized fallback. These are residual risks.
- **If maps stall**, monitor point age, Redis memory and rejected writes, signal failures, the age of the oldest unrelayed event and pending availability. Investigate sustained Redis usage above 70% or an event waiting over 30 seconds. Treat these as proposed alerts, not installed monitoring. Redis restart requires fresh consent. For rollback use the [location runbook](../deploy/location/README.md). Never clear all caches or restart unrelated workloads to clear a map issue.
- **Before expansion**, run a separate realistic TLS and MariaDB environment for at least 30 minutes at forecast peak plus a double-peak burst. Mix logins, delivery actions, viewers, multiple branches, ticket renewal, dropouts, customer switching and reconnects. Compare with tracking disabled. Suggested gates are zero unauthorized reads, zero duplicate custody changes, no legitimate exit throttling, no more than 10% regression in p95 shipment latency, p95 accepted update to marker under three seconds and p95 moving fix age under 25 seconds on healthy links. Test on real phones. These gates have not been certified.
- **For larger fleets**, isolate PHP pools, use shared atomic rate counters and cache for replicas, separate the volatile position store from the broker, and distribute gateways across hosts. Keep signing keys private and consistent within each environment. Replace host-local transport dependencies deliberately. The Lua operation spans multiple keys and assumes one Redis primary. Do not point it unchanged at a sharded cluster. Prove failover, backup restore, identity revocation and database recovery with agreed recovery objectives before advertising availability.

On staging run `runuser -u nwc-staging -- php8.3 scripts/mobile-health.php` from the Laravel directory. It checks aggregate relay backlog and age, publication configuration and socket permissions, and Redis usage and policy. Exit 0 means these checks passed, 1 means inspect warnings and 2 means wrong environment. It does not publish or test end-to-end delivery. It is manual. No scheduled job is installed.

Run from the repository root on an isolated test host with the [location dependencies](../deploy/location/README.md).

~~~sh
php8.3 deploy/location/capacity-probe.php
python3 deploy/location/traffic.py --operators 1 10 50 75 100 1000
python3 deploy/location/traffic.py --operators 10 --cores 0.5 --workers 2 --http-ms 500
python3 deploy/location/traffic.py --operators 50 --viewers 2 --interval 5
~~~
