# FCP supplier-payment register

Admin entry point: `/fcp`. Website configuration: `GET /api/fcp/rate`.

FCP records supplier-payment obligations and confirms receipt; it does not send money or collect a client payment. Public website enquiries continue by email.

- `amount` is the principal in the selected **client payment currency**.
- `handling_fee` is principal × basis points / 10,000, rounded half up to cents.
- `total_funds` is principal plus handling fee, in client currency.
- `supplier_amount` is principal converted into **supplier receiving currency**; handling fees are not remitted to the supplier.
- Rates reuse `currency_exchange_rates`: direct, inverse, or cross through configured USD rates. Missing rates never silently become 1:1. Effective rate and source-rate snapshot are saved.
- Dubai and China are payment routes, independent of supplier currency/location.
- Default fee is 200 basis points (2%). Default changes affect new records only.
- Supplier receipt confirmation records actual receipt time, payment reference and staff identity. This is a manually verified status, not bank-provider verification.
- Paid records cannot have their fee edited. A supervisor may reopen an incorrect confirmation with a reason; history is retained.
- Creation has a unique form key; changed-payload replays, stale fees/rates and concurrent modifications are rejected.
- Excel export uses the current filters and branch scope, caps at 10,000 rows, separates currencies and writes user text as strings to prevent spreadsheet formulas.

Permissions in the FCP group: `view-fcp`, `create-fcp`, `confirm-paid-fcp`, `export-fcp`, `supervise-fcp`. Existing top administrators retain access through the shared policy. Other roles must be assigned explicit permissions using the existing ACL. No individual staff IDs are hard-coded. Supervisor authority controls both default fees and pending-record fee changes.

`fcp_events` retains creation, fee changes, supplier confirmations, corrections and export events. Financial tables are intentionally not destroyed by migration rollback.

Tests: `vendor/bin/phpunit tests/Feature/FcpPaymentsTest.php`; browser UAT uses `tests/Browser/fcp-router.php` against a guarded disposable SQLite database, never live records.
