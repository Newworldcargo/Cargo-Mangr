# Staging collection planner

The service uses [Greenwebb matching-engine v0.10](https://github.com/Greenwebb/matching-engine/tree/b7b1d52b1fb1cebbf6bbbd7870fe89d717c7eed4) with the upstream go.mod and go.sum. Build outside the Laravel tree. On this host the tested toolchain is Go 1.25.14 linux/amd64.

```sh
git checkout --detach b7b1d52b1fb1cebbf6bbbd7870fe89d717c7eed4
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

Only loopback is bound. Never add a public reverse proxy. The service runs under a separate dynamic user and holds a single local bbolt writer. Private state and three daily backup slots live under /var/lib/nwc-staging-matching. Local copies do not cover host loss. Follow the [upstream maintenance runbook](https://github.com/Greenwebb/matching-engine/blob/b7b1d52b1fb1cebbf6bbbd7870fe89d717c7eed4/docs/RESILIENCE.md) before restoration or retention changes. Monitor disk usage, service restarts and memory. Admission settings are limits, not measured capacity.

The systemd manager loads a private credential copy at startup. Rotate the matching client and principal files together and restart the service. Separate rehearsal and staging tenants use different keys. Neither can publish dispatches or change custody. To stop the pilot disable the Laravel integration first, then stop the unit. Preserve the state directory and credentials. Do not start a second writer.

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

Use the [NWC request format](https://github.com/Greenwebb/matching-engine/blob/b7b1d52b1fb1cebbf6bbbd7870fe89d717c7eed4/NWC.md) and [shift schema](https://github.com/Greenwebb/matching-engine/blob/b7b1d52b1fb1cebbf6bbbd7870fe89d717c7eed4/DISPATCH.md). The operator supplies verified inputs. Never pipe a raw mobile request into a command.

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

## Upgrading an existing 0.9 installation

Build the pinned commit above. Back up the installed executable and principals.json privately. Stop only nwc-staging-matching and copy the closed engine.db with its original ownership and mode. Add plans.read to each planner principal without changing keys or other principals. Install the tested binary and restart. Run readiness and both rehearsals before enabling any new workflow. If startup fails, stop the unit, restore the previous executable and principals and assess database compatibility before restarting. Never overwrite newer decisions with a snapshot.

## Local team matching

Go 0.10 ranks two independent dispatch.delivery legs. The customer pickup goes to the approved branch handoff with an Agent. A Driver takes the parcel from that handoff to the recipient. The current mobile workflow requires both operators to accept before pickup. The handoff is a configured physical meeting point for this branch. Leave branches with variable meeting points disabled.

1. Keep NWC_MATCHING_AUTO off until a real handoff and a dedicated vehicle per operator have been verified. Configure NWC_MATCHING_HUBS as a JSON object keyed by branch ID, each containing numeric lat and lon. Both the hub and booking pins must pass the existing local service-area check. NWC_MATCHING_RADIUS_M defaults to 5000 and supports 1 through 10000. Use the same private cache for CLI and HTTP workers. Set NWC_MATCHING_AUTO=true only for the approved pilot after consent and location retention review. Disabling it stops new matches and leaves committed jobs intact.
2. Feed verified, consented check-ins during service through the trusted backend method DeliveryMatching::observe or the command below. Supply grant (current access event ID), role (agent or driver), vehicle (stable dedicated fleet reference), positive capacity_g, position (lat and lon), observed_at (Unix seconds) and consent=true. The trusted fleet source must validate vehicle, load capacity, location accuracy and permission. Never pass an unverified phone request or reuse customer live-location shares. Going offline invalidates the availability revision. Stop refreshing when consent ends. Observations expire for selection after 60 seconds. Go persists its most recent observation and backups independently.
3. For an approved paid local booking, send to Dispatch without picking a driver. Open Mobile delivery, confirm the total load in grams and choose **Match and send offer**. An authorized dispatcher initiates selection. There is no background job that assigns on payment. Laravel requests POST /v1/plans twice in offer mode using role and branch capabilities. Go evaluates proximity, freshness and capacity. No customer names, phone numbers, addresses or payment records go into those requests.
4. Laravel locks the shipment, rechecks payment, revision, branch, access, availability, float, distinct operators and existing work, assigns the captain and creates a single 15-minute mobile offer atomically. The audit event is shipment_team_match. The existing Agent and Driver acceptance, scan, payment, custody, incident and Customer confirmation contracts remain in effect. There are no new mobile endpoints. A declined or expired offer returns to staff for review. Existing jobs, manually assigned captains, international shipments and missions stay outside this action.
5. On shortage, incomplete search or network failure, refresh before retrying or use manual dispatch. The integration does not create engine demands or employee_auto reservations. Those would compete with Laravel acceptance and expiration. Live rerouting and truck custody transfers require separate reconciliation before activation.

~~~sh
runuser -u nwc-staging -- php8.3 artisan nwc:matching courier < verified-check-in.json
~~~

### Verification

Run the staging rehearsal above for both collection and generic delivery smoke checks. In an isolated Laravel test checkout with SQLite in memory, a disposable Redis and access to the private rehearsal credentials, run the three test classes CollectionPlannerTest, ShipmentDispatchTest and MobileOperationsTest. To exercise the real Go client in the automatic team case use the command below. The test only forwards loopback requests for the rehearsal tenant. External payment and notification transports stay simulated.

~~~sh
NWC_GO_REHEARSAL=1 vendor/bin/phpunit --filter 'automatic team'
~~~

Physical device acceptance still requires an authorized branch, fresh check-ins and verification of the handoff in the field. The rehearsal is independent of these inputs.
