# Local delivery earnings and float

For the implemented staging subset see the [operator wallet contract](operator-wallet.md). This document describes the broader proposal. No balances, entitlements, endpoints or payment behavior change with this document. Start with standalone Lusaka local deliveries paid through the customer app in ZMW. Keep international onward legs, payroll and automated withdrawals outside the first release. All customer payments go through the mobile apps. Drivers cannot collect money. NWC fuel and operating expenses are outside this system.

## What exists

- CustomerPortalApi WalletController creates a USD wallet by client on demand. Its topUp method posts the requested amount without a verified provider settlement in that method. Treat these balances as unverified for this design. Review access and disable unverified credits before enabling any spend or withdrawal against them.
- Cargo TransactionController and MissionStatusManagerHelper already use the transactions table for drivers, clients and branches. The delivery entry can include shipping, tax, insurance and money collected on behalf of others. Keep the existing reports and their meaning. Never convert that sum into operator pay.
- ShipmentPaymentSummary handles multiple receipt representations. Reuse the authoritative settled shipment payment and reconcile its invoice, receipt and refunds. Never sum provider events and mirrored receipts as separate payments.
- Mobile Dispatch records collection, handover, receipt, presentation and customer confirmation. The assignment references a specific Agent and Driver grant. Resolve the payee at service time and retain it across grant renewals. A grant ID alone cannot own a wallet.

## Work eligibility and purchased float

Use the approved Shipment Team membership to determine eligibility. The following operating models share the same identity and approval infrastructure.

| Membership | Float requirement | Compensation |
| --- | --- | --- |
| Internal driver or internal agent | Exempt | Full-time or approved incentive terms |
| External partner using the Agent app | Purchased float required | Independently configured commission |
| External driver | Proposed purchased float requirement, confirm before enabling | Independently configured commission |

An internal employee can earn commission without buying float. An external partner can buy float and earn commission on the same account. Neither customer status nor a web admin permission confers a float exemption. Keep the approved membership separate from work availability. A person working under different terms in each app must receive independent decisions.

- The backend shows Approved with a separate work status such as Float required. A shortfall makes the operator unavailable for new work. Keep login, profile, earnings, wallet, top-up, support and accepted jobs accessible. Never suspend the underlying membership because of a shortfall.
- Check available purchased float when going online in MobileOperationsController::availability, when selecting both operators in Dispatch::offer, before exposing a new driver offer and again in Dispatch::act at acceptance. Recheck under the wallet lock to prevent concurrent acceptances spending the same funds. Always allow going offline. Workboard must reflect effective eligibility even if the previous availability flag is still true.
- Once an operator accepts a job, preserve their ability to complete custody, handover and delivery. A shortfall must not end an active trip. If funds run out, clear online availability for future offers. After a confirmed top-up, let the operator choose Go online again.
- Proposed app response fields include floatRequired, availableFloatMinor, minimumFloatMinor, currency, canGoOnline, canAcceptNewWork and reasonCode. Return FLOAT_REQUIRED for insufficient funds. Keep role denial, suspension and expired sessions distinct. The app displays Buy float and refreshes eligibility after settlement. No continuous balance polling is needed.
## Configurable float policies

Proposed admin screen under Shipment Team → Float settings. Keep business amounts and schedules in approved, versioned policies. The examples below are illustrative. No live fee has been selected.

| Setting | Options and controls |
| --- | --- |
| Coverage | Branch, operator type, role, individual membership, currency and effective dates. Resolve an approved individual override before a branch policy and then the organization default. Reject conflicting policies at the same priority. Internal memberships remain exempt. |
| Charging model | Minimum balance only, daily access, fixed fee per completed delivery or percentage of eligible delivery charges. Select one model per membership. Stacking charges is disabled. |
| Daily fee | Amount in minor units, optional weekday amounts and free service dates, local time zone, daily cutoff and charging trigger. A free day is explicit. Missing pricing requires review. |
| Daily trigger | Recommended first successful go-online per service day. An optional first accepted delivery trigger requires eligibility checks before going online and at acceptance. No automatic charge for an inactive day. |
| Balance rules | Minimum retained balance after deduction, low-balance alert threshold, top-up minimum and maximum. Never permit negative available float. |
| Delivery fee | Fixed amount or basis points, eligible fee codes, rounding rule, per-job maximum, daily spending cap and handling when capped. Reserve on acceptance and release once on qualifying cancellations or expired downstream offers. |
| Commission | Fixed or percentage incentive, eligible fee lines, limits and release schedule. Display both the commission and any float cost before work begins. |
| Exceptions | Approved waivers with expiry, refund conditions for outages or no assignments, reviewer permissions and a reason for each adjustment. Refunds use linked reversals. |

### Daily access sequence

1. Show the operator the applicable fee, service-day boundary, minimum retained balance and projected balance before confirmation. Use server time and a named time zone such as Africa/Lusaka. A service day runs from the configured local cutoff to the next cutoff. It is independent of handset time.
2. Check approval, role, branch and other eligibility first. Under a transaction lock the wallet, re-read the terms and check for an existing paid entitlement. If the displayed quote changed, ask for fresh confirmation. For the go-online trigger, debit the daily fee, record access and set availability in the same transaction. For the acceptance trigger, debit and record access atomically with successful acceptance. Failed attempts never consume float.
3. Enforce one daily entitlement per stable billing membership and service day with a database unique constraint. Repeated taps, reconnection, device swaps, replacement grants and concurrent requests must reuse it. Store the policy version, charge, currency and exact coverage interval. Changing the rate, branch or cutoff cannot trigger a second charge during covered time. Apply approved changes at the next uncovered boundary.
4. An already paid operator only needs the retained minimum. With a zero retained minimum, paying the exact daily price provides access for the entire covered day. If funds are insufficient, return the shortfall and a top-up action. A successful purchase never spends the balance automatically.
5. At cutoff, expire access to new work even if the app remained online. Check expiry on offer and acceptance without polling every wallet. Existing deliveries remain completable. Require fresh confirmation before the next fee. A refund must record whether access continues or ends, and must never cause a silent recharge.

Example for the go-online trigger with K50 available, K10 daily and K5 retained minimum. First go-online leaves K40. Reconnecting that day leaves K40. Skipping the next day also leaves K40. With K12 available on a new chargeable day, the operator needs K3 more before paying K10 and retaining K5.

### Approval and reporting

Require separate permissions to draft and approve terms. Show the old and new daily charge, affected operators and start date before approval. Preserve historical rates. Report fee days, daily deductions, refunds, float remaining and commissions separately by operator, branch and date. Verify simultaneous requests, cutoff crossings, a device offline overnight, insufficient funds, exact balance, free days, rate changes, role exemptions and reversal retries before enabling charges.

## Terms and approval

Extend Shipment Team with separate employment type (staff or external) and pay basis (salary only, fixed per service, percentage or salary plus incentive). A full-time employee can also earn incentives. Record the approved payee, role, branch, service, currency, effective dates, eligible charge codes, rate in basis points or fixed minor units, cap and float policy. Confirm whether an organization or its individual worker receives payment. A partner organization needs a stable verified identifier before it can receive funds. A free-text name is insufficient.

Create new terms as pending. Require a separate authorized reviewer for rate changes. Separate permissions for viewing earnings, proposing terms, approving terms, issuing float, reconciling advances, approving adjustments and releasing payouts. Enforce branch scope, prevent impersonation and self-approval, and keep a decision history. Existing operators retain access and remain unconfigured until reviewed. Never infer zero pay or a default commission. Send unconfigured jobs to an exception report during the pilot.

At acceptance, save the approved terms version and the agreed fee breakdown per assignment and leg. Show the operator an estimate. Preserve the snapshot through rate changes and app retries. Reassignment before service cancels the previous estimate. After custody begins, require review of evidence for each completed leg. Prevent duplicate pay for the same service when one identity holds multiple roles.

## Proposed settlement sequence

1. The backend calculates the eligible fee from approved billing lines, initially local base_fee, distance, weight and vehicle less applicable discounts. Exclude taxes, insurance, goods value, collection principal, other services and international freight. Hold ambiguous allocations for review. Validate combined agent and driver allocations against the allowed budget.
2. Record customer payment only on verified settlement. A success screen, pending intent, GPS point or wallet top-up does not prove payment. A partial payment keeps the release on hold.
3. Record Agent handover after the Driver acknowledges receipt. Record Driver completion on customer confirmation. A missing confirmation, failed delivery, return or dispute enters review. The recommended pilot holds both earnings until completion and full verified settlement, regardless of which event arrives first.
4. Calculate each leg in integer minor units with one explicit rounding rule. Example only, ZMW 100 eligible and ZMW 25 excluded produces ZMW 30 Driver at 30% and ZMW 10 Agent at 10%. ZMW 60 of eligible revenue remains before expenses. No physical cash changes hands with either operator.
5. Release eligible earnings after the agreed dispute window. Reserve approved payouts atomically, reconcile by unique provider reference and move to paid only after confirmation. A timeout stays under review until reconciled. A confirmed failure returns the reservation once. Link refunds to compensating entries. After payout, send recovery to finance review without taking money from an unrelated balance.

## Separate balances and float

| Account | Meaning | Control |
| --- | --- | --- |
| Customer | Verified customer funds or refund credit | Keep separate by customer and currency |
| Operator earnings | Pending, available, reserved for payout, paid and reversed | Separate by payee, role and currency |
| Purchased float | Funds an operator buys through the app to qualify for new work | Track verified credits, reservations, agreed usage, releases and reversals separately from earnings |

Create a dedicated operator top-up payment intent bound to the payee, membership, amount and currency. Credit only once after verified provider settlement. Pending or failed purchases never unlock work. Reject replay, wrong currency, wrong owner and mismatched amounts. Keep customer shipment payments separate. A reversed top-up requires a balance recheck. Never use accrued commission or customer credit to cover a float shortfall automatically.

## Backend and app contract proposal

Use the existing relational database. Record immutable, balanced journal entries per currency, with a unique business event key and reversal links. Lock the relevant settlement and payee records in a transaction. Store one entitlement per fulfilled service leg and payee, protected against replay, grant replacement and reassignment. Derive balances from entries and reconcile any cached totals. Use the existing queue or outbox for notifications. A socket may request a refresh but must never authorize a payment.

Proposed read-only routes under /api/v1/mobile/{role} for agent and driver are GET earnings/summary and GET earnings/entries with cursor pagination. Return currency, integer amountMinor values, period, role, settlement status, service reference, approved basis, adjustments and release timing. Resolve the operator from the app token. Keep customer financial data and admin privileges out of operator responses. Use the admin dashboard for staff reports with date, branch, role and payee filters. Keep historical earnings available to finance after suspension.

Track offers, acceptance, completed legs, on-time rate, failed deliveries, returns, gross eligible fees, earned commission, pending and available amounts, payouts, reversals, float purchased, available and reserved, time blocked by insufficient float and discrepancies. Define completion by custody evidence. Show salary-only workers their delivery metrics without presenting payroll as zero earnings. Count each shipment once in company revenue even when multiple operators participate.

## Rollout and regression gates

1. Confirm business rules. Add terms and approval behind a staging feature flag. Keep unconfigured users and old shipments unchanged.
2. Run shadow calculations without posting spendable balances. Compare against hand-calculated prepaid trips, partial payments, discounts, multi-role payees, rate changes, cancellations, reassignments and refunds. Require exact agreement per currency.
3. Expose read-only reports after branch and role isolation tests. Verify duplicate callbacks, concurrent approvals, out-of-order completion and payment, suspension, restoration and payout retries. Compare existing dispatch, customer receipts, staff permissions and legacy transaction totals before and after.
4. Enable reviewed settlement batches only after finance sign-off. Enable purchased float only after verifying settlement and approving the pricing policy. Test internal exemptions, low balances, concurrent offers, top-up retries, reversals, active-job completion and role isolation. Keep a kill switch for new postings and retain all history for reconciliation.
