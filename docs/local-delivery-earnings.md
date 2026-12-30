# Local delivery earnings and float

Design proposal for staging review. No balances, entitlements, endpoints or payment behavior change with this document. Start with standalone Lusaka local deliveries paid through the customer app in ZMW. Keep international onward legs, cash collection, operator deposits, payroll and automated withdrawals outside the first release.

## What exists

- CustomerPortalApi WalletController creates a USD wallet by client on demand. Its topUp method posts the requested amount without a verified provider settlement in that method. Treat these balances as unverified for this design. Review access and disable unverified credits before enabling any spend or withdrawal against them.
- Cargo TransactionController and MissionStatusManagerHelper already use the transactions table for drivers, clients and branches. The delivery entry can include shipping, tax, insurance and money collected on behalf of others. Keep the existing reports and their meaning. Never convert that sum into operator pay.
- ShipmentPaymentSummary handles multiple receipt representations. Reuse the authoritative settled shipment payment and reconcile its invoice, receipt and refunds. Never sum provider events and mirrored receipts as separate payments.
- Mobile Dispatch records collection, handover, receipt, presentation and customer confirmation. The assignment references a specific Agent and Driver grant. Resolve the payee at service time and retain it across grant renewals. A grant ID alone cannot own a wallet.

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
| Company advance | NWC funds issued for approved expenses | Limit by branch and operator, require receipts and return of unused funds |
| Cash in custody | Cash collected for NWC or a merchant | Only enable with collection limits, handover confirmation and daily reconciliation |
| Operator deposit | Operator-funded working balance, if explicitly required | Separate policy and reconciliation before launch |

For prepaid deliveries start with zero required operator float. For a ZMW 200 company advance, ZMW 140 of approved fuel receipts and ZMW 60 returned close the advance. Neither entry changes earnings. A ZMW 20 discrepancy remains outstanding for review. Never deduct customer payments, advances or shortages automatically from salary or commissions.

## Backend and app contract proposal

Use the existing relational database. Record immutable, balanced journal entries per currency, with a unique business event key and reversal links. Lock the relevant settlement and payee records in a transaction. Store one entitlement per fulfilled service leg and payee, protected against replay, grant replacement and reassignment. Derive balances from entries and reconcile any cached totals. Use the existing queue or outbox for notifications. A socket may request a refresh but must never authorize a payment.

Proposed read-only routes under /api/v1/mobile/{role} for agent and driver are GET earnings/summary and GET earnings/entries with cursor pagination. Return currency, integer amountMinor values, period, role, settlement status, service reference, approved basis, adjustments and release timing. Resolve the operator from the app token. Keep customer financial data and admin privileges out of operator responses. Use the admin dashboard for staff reports with date, branch, role and payee filters. Keep historical earnings available to finance after suspension.

Track offers, acceptance, completed legs, on-time rate, failed deliveries, returns, gross eligible fees, earned commission, pending and available amounts, payouts, reversals, outstanding advances and discrepancies. Define completion by custody evidence. Show salary-only workers their delivery metrics without presenting payroll as zero earnings. Count each shipment once in company revenue even when multiple operators participate.

## Rollout and regression gates

1. Confirm business rules. Add terms and approval behind a staging feature flag. Keep unconfigured users and old shipments unchanged.
2. Run shadow calculations without posting spendable balances. Compare against hand-calculated prepaid trips, partial payments, discounts, multi-role payees, rate changes, cancellations, reassignments and refunds. Require exact agreement per currency.
3. Expose read-only reports after branch and role isolation tests. Verify duplicate callbacks, concurrent approvals, out-of-order completion and payment, suspension, restoration and payout retries. Compare existing dispatch, customer receipts, staff permissions and legacy transaction totals before and after.
4. Enable reviewed settlement batches only after finance sign-off. Introduce advances, cash collection or deposits separately after selecting the float model. Keep a kill switch for new postings and retain all history for reconciliation.
