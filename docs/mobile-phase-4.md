# Phase 4 · Local delivery on staging

[Dispatch](https://staging.newworldcargo.com/en/admin/shipments/dispatch) · [Mobile operations API](mobile-operations.md) · [Billing and wallet contract](mobile-phase-3.md) · [Live GPS](mobile-live-location.md)

## Rehearsal

Use a dedicated local booking, three different verified logins and a single operating branch. The customer needs access to their own shipment. The Agent and Driver each need the correct grant. A person may hold multiple roles across the system. One person cannot be both sides of this handover or confirm their own work as the customer.

1. Customer creates a local quote, saves the draft and submits it. The booking waits for staff review. Staff check pickup, recipient, route and cargo before converting the booking and approving the shipment. Use the existing Send to dispatch action. Driver assignment may wait until after payment.
2. Open **Dispatch → Mobile delivery** for that shipment. Issuing a bill requires both dispatch and shipment payment permissions. Confirm the ZMW charge against the booking. Signed prices are fixed. When advance pricing was off and the portal draft has no stored price, authorized staff enter the agreed price in ZMW. The booking records this amount for percentage terms. The invoice retains the original quote amount and the action is audited. Do not enter a collection amount for the driver.
3. The customer pays through **Bills**. Do not simulate payment by editing the paid flag. The server matches the customer, local booking, completed invoice, successful mobile-money intent in the sandbox or an explicitly recorded staging live collection and non-refunded receipt. Dispatch can queue a shipment before payment. Only a verified payment releases this local delivery for an offer. Check Finance if an existing invoice has conflicting charges.
4. Use **Assign driver** on the queue, then **Mobile delivery → Send offer**. Pick a branch agent, route position and validity in minutes. This uses the same service as the existing CLI. An offer is directed. It does not broadcast customer details to other workers. Operators need approved access and sufficient float or exemption under their existing plan. Both must be online to accept. Refresh after a conflict.
5. The Agent accepts. The assigned Driver sees the next offer and accepts. Each app must confirm its own quoted fee and terms. Holds reduce available float. On decline or expiry, review the queue and send a fresh offer. Driver reassignment through Dispatch is blocked during an active offer or custody. If the assigned person loses access mid-delivery, escalate to dispatch for custody reconciliation.
6. The Agent collects and releases using the parcel label. The Driver receives with the matching label. Custody stays with the Agent until receive succeeds. Only the current operator can share coordinates for the selected stop with explicit consent. The client supplies coordinates, Laravel validates them and the customer's authorized map reads them from the backend. A location outage does not prevent custody actions.
7. The Driver presents the parcel. The customer confirms receipt. Retry a lost response with the same revision and body. Confirm the same receipt and exactly one set of ledger postings. The customer dashboard and shipment reflect delivery. The Driver cannot collect money or self-confirm delivery.
8. Dispatch shows the latest assignment state and its activity. Top administrators can inspect the agreed amounts here and review posted entries in **Shipment Team → Float & earnings**. Commission remains pending. No automatic payout, refund, SMS or external transfer is part of this flow.

## Mobile integration

Use the existing Customer, Agent and Driver contracts. No new mobile endpoint or permission is required. Keep Bills and Performance as the financial entry points. The dispatch forms are authenticated web actions. App tokens cannot issue a bill or choose another operator.

| Transition | Next state | Who acts |
| --- | --- | --- |
| Offer | agent_offer | Dispatch |
| Accept | driver_offer | Agent |
| Accept | assigned | Driver |
| Collect | collected | Agent |
| Release | handover | Agent |
| Receive | in_transit | Driver |
| Present | awaiting_customer | Driver |
| Confirm | delivered | Customer |

Always use the latest server assignment id, actions and revision. Discard local eligibility on session loss. Refresh lists on reconnect. A signal, GPS sample or scan alone never changes custody.

## Verification boundaries

MobileOperationsTest runs the complete sequence with both manual and signed pricing in a disposable database. It includes a simulated provider, a refused refunded receipt, replay protection, one-time GPS exchange, fee reservation, commissions and delivery confirmation. Separate Redis integration tests exercise demand-driven sharing and session expiry. ShipmentDispatchTest covers the existing staff queue.

Physical-device rehearsal still needs an approved distinct pair, a separate customer, active terms where applicable and a configured sandbox. Never use copied customer shipments, real funds or production provider keys for this check.

## Backend acceptance evidence · 31 December 2026

The [reviewed mobile revisions and reproduction steps](mobile-client-review.md) now cover the Customer saved-payer fix and both local pricing paths. The PHP tests exercise Laravel with disposable data and simulated provider responses. They check the invoice-to-receipt link, amount, shipment, two work agreements, one fee, two pending commissions and an identical receipt after confirmation replay.

The adapter harness replays the recorded Laravel results through the reviewed app code. It compares request paths and bodies, loses the first collection response deliberately, recovers the paid invoice, and validates all six operator actions and two Customer confirmation responses. It also checks that a legacy saved method clears the payer. Rerun the PHP tests before every replay in a fresh private directory. Keep fixture files out of source control.

### Integrated delivery rehearsal

The backend at `7d4a919e` was checked with Customer `bad23745`, Agent `d0a40fe2` and Driver `b04bc43b`. The rehearsal uses a disposable database, simulated provider responses and isolated notification listeners. Four scenarios cover staff and signed pricing, signed callback replay and missed-callback recovery. Staff conversion, approval, dispatch, billing and offers use the HTTP routes. The test provisions operator terms directly and buys float through the wallet API.

| Test pricing (ZMW) | Customer receipt | Agent float purchase | Delivery fee | Agent commission | Driver commission | Recorded contribution |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Staff price | 100.00 | 10.00 | 5.00 | 10.00 | 2.50 | 92.50 |
| Signed quote | 89.20 | 10.00 | 5.00 | 8.92 | 2.50 | 82.78 |

These are fixture values. The Agent's remaining float is ZMW 5.00. Both commissions remain pending. A repeated purchase or verification posts one credit. Customer confirmation replay produces one delivery event, one fee and two commissions. The financial overview excludes the float purchase from contribution.

Across both pricing paths, each of the six operator actions recovers from a simulated lost response with one POST followed by one activity GET. Neither app repeats the write. Missing, stale, mismatched and empty evidence cannot authorize a repeated action. The Agent remains custodian until Driver receipt. A disputed delivery draft leaves the Driver as custodian. Rejected or stale Customer confirmations leave the job awaiting confirmation with no delivery fee or commission posted.

The staged routes returned JSON 401 for unauthenticated Customer dashboard and invoice intent reads, and for both operator manifests, activity feeds and wallets. Staging mobile collections were enabled at verification. Treat any prompt as a potential debit. The app component resume checks used mocked native events. Installed builds, actual device restarts, live payment settlement, physical scans and real GPS remain separate checks.

### Staging operator check

Run `python3 scripts/phase-4-readiness.py` from the backend Git checkout on the staging VPS. It compares the scoped mobile files in the local deployment against HEAD, checks registered migrations and resolves representative routes without dispatching them. It checks effective sandbox configuration locally without printing credentials or contacting Lipila. A successful result does not verify provider credentials, external webhook delivery, installed app versions or the entire server revision.

On 31 December, 128 scoped files matched backend revision 84a9ce6c. Migrations, route resolution, sandbox API host, callback URL and provider selection passed. Collection was disabled and the provider configuration was incomplete. Keep payment rehearsal on hold until approved sandbox credentials are configured and the readiness checks pass. Use the existing staging secret store for LIPILA_SECRET_KEY and LIPILA_WEBHOOK_SECRET. Confirm sandbox ownership before enabling LIPILA_ENABLED. Keep production credentials and copied customer data out of this rehearsal.

For device sign-off record only app build and update IDs, reviewed commits, test time, pass or fail per step, callback verification outcome and reconciled posting counts. Omit customer details, tokens, phone numbers, coordinates and raw provider payloads.

## Live mobile collections on staging

**Real money moves when a payer authorizes a live collection.** The simulated rehearsal above still runs with provider fakes. Before device testing check the active mode on the staging VPS. Use fresh bills and reconcile each real receipt in the merchant account. A staging receipt does not update the production database. Never ask a customer to pay a copied invoice again.

```sh
sudo -u nwc-staging python3 /srv/nwc-staging/app/scripts/staging-lipila.py status
```

With live mobile collections enabled, Customer Bills and eligible Agent and Driver wallet purchases use the [Lipila production collections API](https://docs.lipila.dev/docs/collections/collections.html). The API payloads stay the same. The payer supplies the mobile-money number. The backend enforces invoice ownership, reviewed ZMW totals, normal wallet plan limits and role eligibility. The mobile UI should clearly identify real payments before a user confirms. No new withdrawal, payout, refund, settlement or transfer API is enabled.

The gateway records references inside the same transaction as the new intent or purchase. Only those references can reach live status verification. Default provider keys remain unset. Staff payments, supplier requests, copied references and the general reconciliation jobs do not use the isolated keys. Customer callbacks require a [valid signature](https://docs.lipila.dev/docs/security/webhook-security.html) and server-side provider verification. Signed operator callbacks trigger the same server-side status verification as the app. A match can credit the purchase while the app is closed. Retry a lost response with the same request ID. Never send another charge to check a pending payment.

The private command accepts enable, status, pause, rotate and resume. Enable and rotate use hidden terminal prompts. Pause before rotating. Keep the same wallet when reconciling outstanding references. Pausing blocks new live requests while allowing verification of previously submitted payments. Changing environment files does not cancel payment prompts already sent. Protect the environment file and exclude it from Git. These staging-only settings do not turn on production mobile payments.

## Recovering missed payment callbacks

No client payloads changed. On reopen, Customer should reload the invoice and its latest intent. Agent and Driver should fetch the wallet and activity before offering another purchase. A previously pending purchase may already be credited. Use the existing verify action for an unresolved ID. Always show a review hold until reconciled. A credit never switches an operator online, approves access or releases a commission.

The dedicated staging timer checks only references in staging_live_collections. The first fallback is eligible after one minute. Each run selects at most 50 due references and stops starting checks after 35 seconds. The retry interval increases from one minute to five minutes after ten minutes, thirty minutes after one hour, and six hours after a day. Verified success, failure and review stop scheduled retries. An unknown outcome stays pending. Neither callback handling nor the recovery command resubmits a collection. The provider may be contacted for status even while new collections are paused.

Deploy migration 2026_12_31_000002_schedule_live_collection_checks and the backend code before enabling the [systemd units](../deploy/collections). The timer runs under nwc-staging independently of the general Laravel scheduler. Use these commands for a read-only check on the staging VPS.

```sh
systemctl is-active nwc-staging-collections.timer
systemctl show nwc-staging-collections.service -p Result -p ExecMainStatus
cd /srv/nwc-staging/app
sudo -u nwc-staging php8.3 artisan payments:reconcile-mobile --report
```

The report only reads local counts by app and status. Investigate review and unmatched records against the merchant statement, original reference, ZMW amount and existing receipt or ledger entry. A failed worker needs investigation even if the next retry succeeds. For rollback, stop the timer before removing worker code. Keep the references and ledger history for reconciliation. The original signed webhook and authenticated app paths remain available when the timer is stopped.
