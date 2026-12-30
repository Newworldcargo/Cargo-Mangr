# NWC staging location store

[Mobile contract](../../docs/mobile-live-location.md) · [Real-time gateway](../realtime/README.md)

A dedicated Redis instance holds short-lived live sharing state. It has no TCP listener, disk persistence or slow log. Keep it separate from application cache, sessions and any Centrifugo broker. The service runs under a dynamic user with a group-restricted socket for the staging PHP pool. The gateway gets only private change signals. The encrypted latest point expires after 45 seconds or sooner. Service and watcher metadata expires within 75 seconds. A stop change invalidates authorization immediately even when the previous Redis key still exists. Do not log request or response bodies, publish dumps, use persistent queues for points or enable Redis persistence.

## Install on the existing Ubuntu amd64 staging host

Use the staging checkout with the service-stop migration applied. Verify the staging domain, database, FPM user and group first. Keep production and other PHP pools unchanged. From the repository root, extract the Ubuntu archive packages into a private work directory. Check package origin, architecture and update status. This approach requires manually refreshing the isolated packages for security updates.

~~~sh
export NWC_LIVE_TEST_DIR=$(mktemp -d)
(
    cd "$NWC_LIVE_TEST_DIR"
    apt-get download redis-server redis-tools libjemalloc2 liblzf1 php-predis
    for package in *.deb
    do
        dpkg-deb -x "$package" .
    done
)
~~~

Run a disposable server from that directory in a separate terminal with the same environment. Use the extracted Predis autoloader and a private socket for integration tests. Never use the staging socket as the test directory.

~~~sh
cd "$NWC_LIVE_TEST_DIR"
LD_LIBRARY_PATH="$PWD/usr/lib/x86_64-linux-gnu" usr/bin/redis-server --port 0 --unixsocket "$PWD/check.sock" --unixsocketperm 700 --save '' --appendonly no --slowlog-log-slower-than -1
~~~

Run scripts/identity-regression.sh --full in a checkout without a live .env with NWC_LIVE_TEST_DIR set, plus python3 -B tests/scripts/test_staging_auth.py. Redis integration tests are skipped if the variable is absent. See the [architecture review](../../docs/mobile-architecture.md) for capacity checks and the manual staging health probe. Stop the disposable server after testing.

For a new install as root, ensure /usr/local/lib/nwc-staging/location and the unit do not already exist. The staging installation uses Redis 7 and Predis 2.2.2. Keep the root-owned libraries separate from Composer and system PHP. Do not enable a shared Redis daemon.

~~~sh
destination=/usr/local/lib/nwc-staging/location
source_dir="$NWC_LIVE_TEST_DIR/usr"
install -d -m 755 "$destination"
install -m 755 "$source_dir/bin/redis-server" "$destination/redis-server"
install -m 644 "$source_dir"/lib/x86_64-linux-gnu/{liblzf.so.1,libjemalloc.so.2} deploy/location/redis.conf "$destination/"
cp -R "$source_dir/share/php/Predis" "$destination/"
install -m 644 deploy/location/nwc-staging-location.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now nwc-staging-location.service
~~~

Verify the Redis PING as nwc-staging and check that /run/nwc-staging-location/redis.sock is accessible only to the dynamic user and staging group. Deploy config/mobile_live.php, the new PHP service and adjacent Lua file, the changed exchange, gateway, controller, routes and proxy renderer. Retain the host's additional web routes. Restart the staging relay. Apply only the two new staging Nginx mobile POST exceptions from the renderer, validate, reload and run the guest probes. The dispatch routes must stay behind Basic Auth, staff session, CSRF, branch and shipment checks.

Monitor service health, memory, TTL expiry, 429/503 counts and socket delivery lag without GPS or credentials. A location-store outage returns 503 on live routes. Existing one-time location and custody work independently. Reconnecting clients must check access and recover the latest authorized snapshot. A restart loses active sharing and requires fresh consent. No automated handover or delivery depends on the store.

## Rollback

Stop the location unit to disable live reads and writes and discard volatile state. Restore the backed up Nginx map, validate and reload. Restore the previous application files and restart the staging relay. Disable the unit if retiring the pilot. Verify ordinary authentication, current stops, one-time sharing and parcel operations. No migration or database rollback is needed.
