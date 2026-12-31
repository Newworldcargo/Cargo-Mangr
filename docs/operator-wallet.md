# Operator float and earnings on staging

[Phase 3 mobile handoff and statement pagination](mobile-phase-3.md)

## Administration

Open Shipment Team → Agents & Partners or Drivers → Driver approvals. A top administrator can open **Float & earnings** for an approved mobile membership. Propose terms and have a different top administrator approve them. The operator cannot administer their own terms. Impersonation is blocked. Approval resets availability for new work. It leaves accepted jobs and their terms intact.

Each user has a separate ZMW ledger for each app. Existing memberships remain unconfigured until enrolled. New external memberships can log in but cannot go online until terms and funds are in place. Staff agents and internal drivers are exempt. A replaced membership requires review of any prior terms. Customer balances, legacy transaction reports and other roles are independent.

| Plan | Balance check and posting |
| --- | --- |
| Balance | Maintain the minimum. No fee or expiry. |
| Fixed | Hold the fixed amount on acceptance. Deduct once at customer confirmation. No daily fee or expiry. |
| Percentage | Same lifecycle, using basis points of the local ZMW booking quote. Missing or nonlocal quotes block the offer. |
| Daily | Confirm the fee on the first successful go-online until the next configured Lusaka cutoff. No background charges or automatic renewal. |
| Exempt | No purchased balance required. Commission remains separately configurable. |

All amounts are integer ngwee. K10 is 1000. A rate of 250 basis points is 2.5%. Percentage calculations round half up. The minimum is retained after fees. With a K20 operation fee and K5 retained minimum, K25 allows one acceptance. K20 is then reserved, leaving K5 available until completion. A decline or expired downstream offer frees the reservation. Existing custody actions remain accessible even when new work is blocked. App sessions and offer expiry keep their existing security and dispatch timeouts. Purchased float does not expire.

## Reconciling an operator wallet

In **Float & earnings**, expand **Compare all postings in ZMW**. This read-only check covers all statement pages for the selected user and role across approved plan changes. The existing top-administrator and impersonation restrictions apply. Staging and testing are the enabled environments.

| Activity | Expected source |
| --- | --- |
| Float purchased | One positive entry per credited purchase. Pending and disputed purchases are shown separately. |
| Daily fees | Each recorded daily debit must match the approved fee and the reference for its UTC coverage end. Offline days have no expected charge. |
| Delivery fees | One debit for each nonzero fee captured at acceptance on a delivered assignment. Active holds remain reserved. |
| Commission earned | One pending credit for each nonzero commission captured on a delivered assignment. |
| Fees restored and commission reversed | An opposite entry for the original amount after independent reversal approval. |

Available float equals purchases plus fee restorations less daily fees, delivery fees and active reservations. Net commission equals pending commission credits less commission reversals. These two balances stay separate. Approved payouts and refunds are shown separately and do not move funds.

A **missing** entry has a source without a corresponding posting. A **mismatch** indicates a difference in amount, terms or daily reference. An **unlinked** entry has no matching source in that wallet. Review the first 20 flagged references against the full statement and original records. Matching totals alone can hide offsetting errors. Opening this view never calls Lipila or writes to the ledger.

The check uses stored purchase outcomes and accepted work terms. It cannot independently verify an external transfer or reconstruct a missing daily consent record. The existing mobile payloads and settlement permissions are unchanged. Run the wallet, delivery and approval tests on a disposable database with `vendor/bin/phpunit --filter 'test_wallet_reconciliation|test_float_|test_finance_cases_are_scoped|test_commission_reversal|test_native_booking_enters_staff_review'`.

## Mobile contract

Use the existing operational bearer token and /api/v1/mobile/{role} where role is agent or driver. Responses use the data envelope.

- GET /dashboard adds float. GET /wallet returns the same eligibility fields with the 50 latest entries, pendingPurchase and purchasesEnabled. An unconfigured wallet may omit amounts. Use reasonCode, eligible and canGoOnline. Only show Buy float when purchases are enabled. Refresh on resume and after actions.
- Configured wallets include fixedCommissionMinor in ngwee and commissionBps in basis points. A zero in both fields means no delivery commission. Use the assignment floatQuote.commissionMinor for the actual quote. Never add a commission to spendable float. During TERMS_REVIEW, previous plan values are historical.
- Send the exact termsId and feeMinor as integers from the quote or daily confirmation. A boolean cannot confirm a fee.
- TERMS_REVIEW needs admin attention. FLOAT_REQUIRED means the wallet is short. DAILY_CONFIRMATION means show the cost and expiry. Display availableMinor, reservedMinor and pendingCommissionMinor separately. Do not spend or withdraw pending commission.
- PUT /availability keeps available and revision. If dailyDueMinor is positive, get explicit consent and add a float object with termsId, feeMinor and confirmUntil from the latest wallet response. Reconnects during paid coverage do not charge again. Never include a new charge on an offline request.
- GET /assignments adds floatQuote on configured offers. Check its reasonCode. LOCAL_QUOTE_REQUIRED needs a local ZMW booking. Show the fee and estimated commission. On confirmed acceptance pass the quote's termsId and feeMinor in a float object alongside the existing action and revision. On HTTP 409 refresh eligibility and quote before asking again. Never blindly retry a changed price.
- POST /wallet/purchases accepts phone, amountMinor and a fresh UUID requestId. Reuse that requestId only for an identical retry. Preserve the returned id. A pending purchase blocks a second purchase. Recover the id from the wallet after restart.
- POST /wallet/purchases/{id}/verify checks the payment with the provider. Refresh after provider completion or manual retry. Status is pending, failed, review or credited. A timeout is not proof of failure. No credit occurs until the provider confirms the matching reference, collection type, amount and ZMW currency. The operator must explicitly go online after funding.

## Limits

[Live mobile collections](mobile-phase-4.md#live-mobile-collections-on-staging) can charge real money on staging. Signed callbacks, app verification and scheduled recovery use the same provider status and locked purchase checks. A successful response may arrive while the app is closed. Refresh the wallet on resume and recheck pending purchases by ID. Review items must be reconciled before another purchase. Customer wallet top-ups remain unavailable.

Commission is an estimate on acceptance and a pending entry on customer confirmation. No automatic payout, refund, salary processing or cross-wallet transfers. Fixed terms apply to the mobile dispatch workflow. Percentage terms require the local booking quote, including charges in that quote. Confirm the final commission basis before any live use.

Per-operator terms support one charging model at a time, a daily cutoff, thresholds, purchase limits and separate commission rates. Branch defaults, scheduled changes, holidays, caps and automated settlement in the broader proposal are future work.
