# Staging collection planner

The service uses [Greenwebb matching-engine v0.9](https://github.com/Greenwebb/matching-engine/tree/b58702c4de47ed92b6208838d5493f7c4f42c68c) with the upstream go.mod and go.sum. Build outside the Laravel tree. On this host the tested toolchain is Go 1.25.14 linux/amd64.

```sh
git checkout --detach b58702c4de47ed92b6208838d5493f7c4f42c68c
go mod download && go mod verify
CGO_ENABLED=0 go test -mod=readonly -p 1 ./...
CGO_ENABLED=0 go build -mod=readonly -trimpath -ldflags="-s -w" -o matching-engine .
```

From the backend checkout, install as root with the path to the tested binary in MATCH_BINARY. Provision only on first installation. The setup refuses to replace existing credentials.

```sh
install -D -m 755 "$MATCH_BINARY" /usr/local/lib/nwc-staging/matching/matching-engine
python3 deploy/matching/provision.py
install -m 644 deploy/matching/nwc-staging-matching.service /etc/systemd/system/
systemctl daemon-reload
systemctl enable --now nwc-staging-matching
curl --fail http://127.0.0.1:9087/readyz
```

Only loopback is bound. Never add a public reverse proxy. The service runs under a separate dynamic user and holds a single local bbolt writer. Private state and three daily backup slots live under /var/lib/nwc-staging-matching. Local copies do not cover host loss. Follow the [upstream maintenance runbook](https://github.com/Greenwebb/matching-engine/blob/b58702c4de47ed92b6208838d5493f7c4f42c68c/docs/RESILIENCE.md) before restoration or retention changes. Monitor disk usage, service restarts and memory. Admission settings are limits, not measured capacity.

The systemd manager loads a private credential copy at startup. Rotate the matching client and principal files together and restart the service. Separate rehearsal and staging tenants use different keys. Neither can publish dispatches or change custody. To stop the pilot disable the Laravel integration first, then stop the unit. Preserve the state directory and credentials. Do not start a second writer.
