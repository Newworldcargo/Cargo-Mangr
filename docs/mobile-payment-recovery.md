# P0.2 · Durable Customer invoice collection recovery

31 December 2026, `feature/mobile-onboarding`. See [mobile source review](mobile-client-review.md) for client revisions and [Phase 3](mobile-phase-3.md) for the existing payment contract.

## Existing protection and gap

Canonical mobile checkout already required a UUID, locked invoice/shipment and bound the request fingerprint to the authenticated client before submitting to Lipila. A second request while the first is unresolved may resolve to the existing intent; previously its key was not stored. The latest-invoice endpoint could also return an unrelated older failed attempt after an ambiguous POST.

## Additive API

`GET /api/v1/payments/invoices/{invoice}/requests/{requestKey}` uses the same authenticated Customer middleware and response resource as the existing intent endpoint. Require a UUID and verify the invoice belongs to the customer. Return the exact original or deduplicated intent with its current status in `data`; return `data: null` if no keyed attempt is recorded. Other owners/invoices cannot resolve the request. The route is read-only with respect to collection creation: existing status verification may reconcile provider state but cannot initiate a charge. Existing latest and intent-ID endpoints are unchanged.

Migration `2026_12_31_000001_create_portal_payment_request_aliases.php` adds the client/key unique mapping to the original intent, invoice and fingerprint. Alias writes occur within the existing locked transaction. A replay with changed details is rejected; a broken alias fails closed. An alias remains tied to the original intent after terminal failure or success. Do not delete aliases while a replay could occur.

Customer persists the request before POST, submits the same UUID in header/body on the single explicit Pay, and resumes using exact GETs. Unknown, missing and conflicting results remain pending. A null lookup is not proof that a delayed POST cannot arrive. No time-based retry/clearance; Finance/branch must investigate a permanently missing request and define a definitive no-submission process. A matching final invoice is required for success or retry eligibility. Agent and Driver's independent float purchase endpoints are unchanged.

## Integrated rollout

The integration branch incorporates ebf9f7ab. It keeps the staging check that rejects mismatched header and body keys. Apply the module migration first, then 2026_12_31_000014_reconcile_payment_request_aliases.php. The canonical table is customer_portal_payment_request_aliases. On an existing installation, pause payment submissions during the switch. The reconciliation migration copies older portal_payment_request_aliases rows using the original owned invoice. It preserves the old table, skips matching records and stops on missing or conflicting mappings. Recheck both tables before accepting new work. Never roll back into a writer that cannot read newer bindings.

The integrated Laravel tests used a disposable database and fake provider. They covered recovery of the original request, a reopened client, conflicting fingerprints, unowned invoices, broken links, migration replay and a single receipt. Physical device storage, concurrent submissions on MariaDB and live settlement remain separate acceptance checks.
