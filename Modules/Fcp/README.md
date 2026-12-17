# FCP supplier-payment register

Admin entry point: `/fcp`. Website configuration: `GET /api/fcp/rate`.

FCP records supplier-payment obligations, supports customer funding, and tracks staff confirmation of supplier receipt.

- `amount` is the principal in the selected **client payment currency**.
- `handling_fee` records FCP's service charge separately in the client payment currency.
- `total_funds` is principal plus handling fee, in client currency.
- `supplier_amount` is the payout in the **supplier receiving currency**. The service charge is collected from the client.
- Supervisors configure independent USD-base rates under **FCP exchange rates**. Cross-currency conversion divides the receiving rate by the sending rate, with the effective rate and source rates saved on the transfer.
- Dubai and China are payment routes, independent of supplier currency/location.
- Default fee is 200 basis points (2%). Default changes affect new records only.
- On the new transaction form, staff with `edit-handling-fee-fcp` can enter a fee percentage and a reason. The estimate updates as they type. The saved fee applies to that transaction, and the reason appears in its history.
- Supplier receipt confirmation records actual receipt time, payment reference and staff identity. This is a manually verified status, not bank-provider verification.
- Paid records cannot have their fee edited. A supervisor may reopen an incorrect confirmation with a reason; history is retained.
- Creation has a unique form key; changed-payload replays, stale fees/rates and concurrent modifications are rejected.
- Excel export uses the current filters and branch scope, caps at 10,000 rows, separates currencies and writes user text as strings to prevent spreadsheet formulas.

Permissions in the FCP group: `view-fcp`, `create-fcp`, `confirm-paid-fcp`, `export-fcp`, `supervise-fcp`. Existing top administrators retain access through the shared policy. Other roles must be assigned explicit permissions using the existing ACL. No individual staff IDs are hard-coded. Supervisors can change the default fee. The explicit `edit-handling-fee-fcp` permission controls individual fee changes on new and pending transactions.

`fcp_events` retains creation, fee changes, supplier confirmations, corrections and export events. Financial tables are intentionally not destroyed by migration rollback.

## Pricing a supplier invoice

Enter the invoice amount in **Supplier receives**. Enter exchange rates as units of each currency per USD. Use 1 for USD.

1. Divide the supplier invoice amount by the supplier currency rate and round to two decimals to get the USD principal.
2. Multiply the USD principal by the configured fee percentage and round to two decimals. The default is 2%.
3. Add the USD principal and USD fee. If the client pays in ZMW, multiply the USD total by the FCP ZMW rate and round the result to two decimals. If the client pays in USD, collect the USD total.

With an invoice of AED 500, AED 3.665 per USD and ZMW 21.15 per USD, the principal is USD 136.43 and the fee is USD 2.73. The client pays USD 139.16 or ZMW 2,943.23. The supplier receives AED 500. The exchange rate carries no separate FCP markup.

Spreadsheet formula, with supplier invoice amount in A2, supplier currency per USD in B2, client payment currency per USD in C2, and fee percentage in D2:

```excel
=ROUND((ROUND(A2/B2,2)+ROUND(ROUND(A2/B2,2)*D2,2))*C2,2)
```

Use 1 in C2 for payment in USD and enter D2 as a percentage such as 2%. Each rounding step is half up. For transfers in the same currency, calculate the fee directly in that currency.

Editing **You send** instead fixes the principal in the client payment currency. The current engine adds the fee in that currency and converts the principal to determine the payout. Customer portal quotes also use that method. The client payment amount includes the fee; the `You send` field represents the amount before fees.

The saved transfer records the payout, principal, fee, total, and rates used. Any difference between the quoted cost and the cost of obtaining foreign currency at settlement is separate from the service fee.

USD receipts for fixed-payout transfers use the original USD pricing steps. Other receipts convert the saved principal and total to USD and show their difference as the fee so the displayed breakdown adds up. If an older transfer lacks a saved USD rate, the receipt shows that the equivalent is unavailable.

Tests: `vendor/bin/phpunit tests/Feature/FcpPaymentsTest.php`; browser UAT uses `tests/Browser/fcp-router.php` against a guarded disposable SQLite database, never live records.
