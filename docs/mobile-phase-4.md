# Phase 4 · Local delivery on staging

[Dispatch](https://staging.newworldcargo.com/en/admin/shipments/dispatch) · [Mobile operations API](mobile-operations.md) · [Billing and wallet contract](mobile-phase-3.md) · [Live GPS](mobile-live-location.md)

## Rehearsal

Use a dedicated local booking, three different verified logins and a single operating branch. The customer needs access to their own shipment. The Agent and Driver each need the correct grant. A person may hold multiple roles across the system. One person cannot be both sides of this handover or confirm their own work as the customer.

1. Customer creates a local quote, saves the draft and submits it. The booking waits for staff review. Staff check pickup, recipient, route and cargo before converting the booking and approving the shipment. Use the existing Send to dispatch action. Driver assignment may wait until after payment.
2. Open **Dispatch → Mobile delivery** for that shipment. Issuing a bill requires both dispatch and shipment payment permissions. Confirm the ZMW charge against the booking. Signed prices are fixed. When advance pricing was off and the portal draft has no stored price, authorized staff enter the agreed price in ZMW. The booking records this amount for percentage terms. The invoice retains the original quote amount and the action is audited. Do not enter a collection amount for the driver.
3. The customer pays through **Bills**. Do not simulate payment by editing the paid flag. The server matches the customer, local booking, completed invoice, successful sandbox mobile-money intent and non-refunded receipt. Dispatch can queue a shipment before payment. Only a verified payment releases this local delivery for an offer. Check Finance if an existing invoice has conflicting charges.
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
