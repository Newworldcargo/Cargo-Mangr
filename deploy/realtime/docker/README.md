# Optional Docker gateway

Run on a dedicated Linux Docker host with Compose v2. The two Centrifugo nodes share an authenticated [Redis engine](https://centrifugal.dev/docs/server/engines). Only the proxy and optional Prometheus join the ingress network. Their published ports bind to loopback. Keep the host TLS proxy, Laravel application, protected publish socket and one supervised relay per database as in the [host runbook](../README.md). Never publish Redis, metrics or the broadcast API externally.

## Disposable verification

Run from this directory as root on an isolated test host with PHP, the checkout's Composer dependencies and Python 3.11+ with websockets 15.0.1. Use a new directory outside the checkout for each deployment. The generator creates private files with numeric container ownership for rootful Docker. Protect the parent and exclude it from routine backups. [Compose secrets](https://docs.docker.com/compose/how-tos/use-secrets/) mount the files read-only.

~~~sh
export NWC_GATEWAY_DIR=/etc/nwc-probe
python3 prepare.py "$NWC_GATEWAY_DIR" --origin https://test.example
export COMPOSE_PROJECT_NAME=nwc-probe
docker compose --profile monitoring config --quiet
docker compose --profile monitoring up -d --wait
python3 benchmark.py --clients 250
docker compose stop gateway2
sleep 6
python3 benchmark.py --clients 100
docker compose start gateway2
docker compose --profile monitoring ps
~~~

The probe uses random private channels and a single burst through the loopback proxy. It refuses real environment origins. It does not measure TLS, phone networks, Laravel ticket or database throughput, sustained traffic or recovery of an existing socket. Test those separately before setting limits. Inspect both up targets at http://127.0.0.1:29090/targets after 30 seconds. Check http://127.0.0.1:28901/health, connection counts, memory, Redis availability, proxy errors and relay backlog. Process exits trigger restart. Unhealthy running containers need operator attention. Remove the disposable stack with docker compose --profile monitoring down -v and retire its disposable key directory.

## Planned cutover and rollback

Use separate hosts, project names, origins and keys for each environment. The ports are fixed. For staging use NWC_GATEWAY_DIR=/etc/nwc-staging-docker, COMPOSE_PROJECT_NAME=nwc-staging and prepare.py with --origin https://staging.newworldcargo.com --existing /etc/nwc-staging-realtime/centrifugo.json to preserve Laravel ticket and publishing keys. Keep the original credentials available to PHP. Never copy staging credentials to production. Fresh deployments use the HTTPS origin as issuer. Production requires its own approved Laravel configuration and issuer, an external TLS endpoint, shared application cache, redundant Redis, failover testing and production authorization review. Current application routes remain staging-only.

After verifying health, change only the staging WebSocket upstream from 18900 to 28900 and the nwc-staging-publish.service proxy target from 18901 to 28901. Check nginx -t, reload Nginx, reload systemd and restart the publish service and relay. Coordinate socket reconnection because the old gateway uses a separate in-memory broker. Verify an authenticated refresh across devices and REST fallback. Preserve outer rate limits. To roll back, restore both upstreams and reload the same services, reconnect clients and verify refresh before stopping Compose. No database changes are required.

The 2,000 connection cap per node is a guardrail. One host, one proxy and one Redis instance have shared failure modes. Keep gateway resources isolated from application workers. Use a managed redundant Redis service and independent hosts before requiring high availability. Do not start multiple relay readers without atomic work claims.
