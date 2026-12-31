# Shipment payment reporting

Use **Shipment service** in the Transactions Report or select a service on Transactions. Both screens default to all services. The service describes the shipment being paid for. A customer can pay for an import online with Airtel or record an offline transfer via staff. Either way, the shipment remains international even during the last mile.

| Filter value | Display | Evidence |
| --- | --- | --- |
| `local` | Local delivery | Accepted local or intercity booking linked to this shipment and its customer |
| `international` | International shipping | Accepted import booking for the same shipment and customer, or legacy air or sea freight with no booking and no booking source |
| `unclassified` | Unclassified | Other records including custom services, incomplete links, disputed ownership and missing shipments |

The backend derives the grouping on read. Correcting a booking or consignment can change the grouping in later reports. Country IDs are unreliable on historic imports. Neither a payment method, a mobile network, a gateway nor a local dispatch proves the shipment service. Mobile clients should continue sending the booking service through the existing booking workflow. Checkout needs no extra parameter.

The optional admin filter `shipment_service` applies inside existing access scopes before display limits. Transactions includes refunds and counts individual transaction records. The Transactions Report preserves the paid shipment and settlement rules, combines split receipts and shows subtotals for the filtered report rows. ZMW and USD are two presentations of the same bills. The on-screen report reads up to 500 transactions before deduplication and additional display filters. Use Excel for the complete filtered date range. Column T carries the service. Existing columns keep their positions.

Run `vendor/bin/phpunit --filter ShipmentServiceGroupTest` against an isolated test database. No historical payments need updating.

## Reconciling collections

In **Transactions**, combine shipment service, payment channel and reconciliation filters. The branch and staff scope applies to the rows, totals and attempt history. The screen reads existing data. Opening it does not contact Lipila, trigger a payment prompt, issue a refund or mark a shipment paid.

| Payment channel | Receipt evidence |
| --- | --- |
| Online | A successful Lipila attempt matches the receipt ID, invoice, shipment, customer, currency and amount. |
| Offline | Recognized manual entries match the invoice receipt number or a split suffix. These include staff-recorded Airtel, MTN and Zamtel transfers. |
| Mixed channels | Both online and offline receipt lines are present. The whole invoice appears once in this separate group. |
| Channel unverified | Missing, mismatched or unsupported evidence requires investigation. |
| No recorded channel | Pending, unpaid or voided invoice. |

Refunded invoices use refunded receipt lines for the original channel. The transaction status records the local refund decision. It does not confirm an external reversal. Voided receipt lines are excluded. Channel totals and shipment service totals each describe the same report rows. Adding the two breakdowns together would double count. Excel column U contains the channel. The existing per-method filters and columns retain their historical rules.

### Failed payments and exceptions

* **Any failed attempt** finds invoices with a failed collection, including later recoveries. A single invoice can appear under multiple attempt filters. Its value enters a given filtered total only once.
* **Failed and still unpaid** narrows follow-up to the current unpaid bill with a positive total, a matching failed attempt, no active payment receipt and no other non-failed attempt on that shipment. Before requesting payment, check the current balance in the existing authorized checkout. The customer initiates any retry. The normal ownership, amount, idempotency and settlement guards apply.
* **Outstanding invoices** includes partial payments. The amount column shows the original bill total. Check the shipment balance for the remaining amount.
* **Lipila pending** includes replaced prompts while they can still settle. **Lipila review** includes conflicts such as late success after a cash override. Compare the attempt reference, amount and time with the merchant record before taking any action. A cash override does not cancel the provider prompt.
* **Lipila confirmed** shows successful attempts, including those subsequently refunded locally. Check the recorded payment channel and refund status separately. The history shows a network only when verified by the provider.

Staging can contain copied payment history. The staging reconciliation worker checks only registered staging references. Use `php artisan payments:reconcile-mobile --report` for their local status counts without provider calls. No API payload changes are required.
