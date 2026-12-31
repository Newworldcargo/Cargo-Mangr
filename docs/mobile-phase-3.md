# Phase 3 backend handoff for staging

[Mobile requirements](https://github.com/georgemunganga/new-world-cargo-mobile/blob/14947362e2a74eb427ce6e0daf6668c3d052cb24/docs/nwc/phase-3.md) · [Assignments, custody and delivery](mobile-operations.md) · [Foreground location](mobile-live-location.md) · [Float plans](operator-wallet.md)

Use https://staging.newworldcargo.com/api/v1 with JSON, the app's bearer token and X-NWC-Mobile-Client set to 1. Send X-CSRF-Token on customer writes. Keep references scoped to environment, account and role. Never collect a mobile-money PIN in the app.

## FIN-01 · Customer Bills

1. Read GET /payments/invoices/{invoice}/intent on entry and after a lost response. Resume any existing attempt. Only an absent or failed attempt permits a new collection.
2. On Pay read GET /payments/invoices/{invoice}/checkout. Require the displayed invoiceId, ZMW, the exact positive amount.amountMinor and mobile-money in methods. A quote alone is insufficient. Empty methods means payment is unavailable. On staging the mobile checkout amount is cached for five minutes for this session and invoice. Recheck the price on a new screen or after expiry. A 422 means refresh and obtain fresh consent. A 503 means the provider is unavailable.
3. POST /payments/intents once with invoiceId, method mobile-money, phone, the selected network when known and a UUID idempotencyKey. Do not send an amount or restart an unresolved attempt. Replays of the same key and details return the original attempt. Mobile checkout excludes card and USD. Existing staff and browser checkout remain separate.
4. Poll only with GET /payments/intents/{id} or the latest-attempt GET above. Status reads may reconcile a provider result. They never initiate a collection. Match invoiceId, method, amount and currency. Require succeeded and GET /invoices/{invoice} reporting paid before exporting GET /invoices/{invoice}/receipt-document. A receipt before confirmation returns 409. Never mark review or processing as paid.
5. GET /wallet and GET /wallet/transactions remain readable. The server refuses POST /wallet/top-ups for all customer clients. The staging proxy deliberately keeps this unsupported write out of the public route list. Wallet is not a valid invoice payment method.

### Mobile money and the network selection

The [Customer billing adapter](https://github.com/georgemunganga/new-world-cargo-mobile/blob/24b89f16ed2851a038355d00ad0c2f780676658f/src/infrastructure/laravel/laravel-billing-actions-adapter.ts) currently sends the phone but omits the network on invoice payment. In confirmInvoicePayment, pass the payer's explicit choice from mobileMoney.provider as `network`. Do not send an untouched default as a selection. The network on a saved method is a prefill choice, not proof of the network used.

Checkout includes `mobileMoneyNetworks` with `airtel`, `mtn` and `zamtel` when mobile money is available. Preserve the existing method and amount checks. The new field is optional for older clients. Omit it if unknown. An unsupported or empty selection returns 422. Example request for POST /payments/intents

```json
{
  "invoiceId": 123,
  "method": "mobile-money",
  "network": "airtel",
  "phone": "+260970000000",
  "idempotencyKey": "10000000-0000-4000-8000-000000000001"
}
```

Generate a fresh UUID per new payment. Keep the same network and details on a retry. Changes to the selection do not authorize a second collection. Recover the previous attempt first.

| API field | Mobile use |
| --- | --- |
| paymentChannel | Online mobile-money intents return `online`. An offline transfer can use the same network. |
| selectedNetwork | Payer or cashier selection, possibly null. The existing intent network field retains its original meaning. |
| confirmedNetwork | A recognized network from authenticated status data or a [signed provider callback](https://docs.lipila.dev/docs/billing/webhook.html) matching a successful collection. May arrive after settlement. |
| paymentMethodLabel | Display this on Bills, history and receipt views. Examples include “Mobile money” and “Mobile money · Airtel”. Never display the gateway name as the payment method. |

Read these additional fields on mobile-money intents and on paid invoices with a matching active online receipt. Prefer the returned label over a hardcoded string. Keep existing labels for offline records. Preserve `method`, `provider` and the invoice's legacy `paymentMethod` for compatibility. Network selection, phone prefixes and gateway brand must never determine settlement or reclassify manual payments. The original amount, currency, ownership and receipt checks remain in force.

## FIN-02 · Performance in the Agent and Driver apps

Use GET /mobile/{role}/wallet?limit=50 for agent or driver. The existing data object adds the following fields.

| Field | Client behavior |
| --- | --- |
| entries[].reference | Stable ledger reference. A purchase reference uses purchase followed by a colon and the purchase UUID. Treat references as opaque. |
| entries[].settlement | Null or an object with id, kind and status. Kinds are refund, payout and reversal. Status is pending, rejected, approved or reversed. Approved never means transferred. |
| nextBefore | Null at end. Otherwise pass as before on the next GET. Limit is 1–50. Use entry id to deduplicate. Refresh the first page for new activity. |
| pendingPurchase | Null or an unresolved pending collection with id, status, amountMinor and createdAt. Explicit verification remains available when purchasesEnabled is false. |
| reviewPurchases | Array of all unresolved review collections for the current identity and role across devices. Preserve references and escalate to dispatch for provider reconciliation. |

Read pendingPurchase and reviewPurchases before deciding whether to show Buy float. A review blocks a new request with 409 PURCHASE_REVIEW. Identical requestId retries recover the same purchase. A mismatched phone or amount returns 409. A review is held until Finance reconciles it. Rechecking a review returns its recorded state. The app cannot release the hold. A wallet failure must not block existing custody tasks.

Keep availableMinor, reservedMinor and pendingCommissionMinor separate. A fee_reversal restores float. A commission_reversal reduces pending earnings only. Daily fee corrections preserve the original coverage interval. Server totals are authoritative. Never sum the visible page as a balance.

## FIN-03 · Finance controls

Open Shipment Team → approved member → Float & earnings → Operator statement. Entries support a full-value review request. A second top administrator must decide. The operator cannot administer their own terms or adjustments. The reviewer must use the current membership. Reject stale cases and submit again. Only one pending or approved case can exist per entry. Rejected cases remain in history. Fee and commission reversals are append-only and cannot be repeated. Purchase refunds and commission payouts are approval records only. No provider transfer, reservation, salary, withdrawal or payment instruction is generated.

For reconciliation match the invoice intent id or purchase UUID to the provider collection reference, ZMW amount and currency, then check the receipt allocation or purchase ledger reference. Record the exception owner and supporting evidence in the Finance review process. Keep provider credentials and personal information out of GitHub. Live settlement requires Finance decisions on the commission basis, withholding, payment timing, refunds, disputes and exception ownership.

## Verification and release

- MobileOperationsTest covers stale price, status recovery, a single allocation and receipt, roles sharing one login, duplicate verification, statement pagination, review holds, confirmation replay, dispatch, custody and GPS demand.
- ShipmentTeamTest covers independent review and duplicate protection. LipilaPaymentsTest covers denial, delayed confirmation, amount and currency mismatches and callback replay.
- Tests use isolated data and simulated provider responses. A physical phone restart, signed sandbox callback and statement reconciliation still require a configured sandbox and approved operator plans. Staging now supports a separately configured [live mobile gateway](mobile-phase-4.md#live-mobile-collections-on-staging). Verify the mode before testing because live payments move real funds.
- Deploy migration 2026_12_30_000013_operator_settlement_cases before the wallet code. Keep the staging callback at https://staging.newworldcargo.com/api/v1/payments/lipila/webhook and retain signature validation. Live operator purchases can also finish by signed callback and scheduled status verification. Use sandbox credentials only with the sandbox API.
