# Mobile API compatibility

[Phase 12 staging verification and Android release gates](mobile-release-readiness.md)

## Reviewed staging clients

All three use `feature/mobile-staging-api`. These revisions describe GitHub source. An installed build or OTA may be older.

| App | Source reviewed | Tested with Laravel fixtures |
| --- | --- | --- |
| [Customer](https://github.com/georgemunganga/new-world-cargo-mobile/tree/2122efaac2e0a861ca694bbf38f2d0542d429179/src/infrastructure/laravel) | Dashboard, bookings, billing, saved-method form, checkout, notifications and proof export | Dashboard, invoice recovery, receipt replay, payer reset, save, list, set default, remove, inbox and read actions |
| [Agent](https://github.com/Greenwebb/ncw-agents/tree/a7eef944584a72c253bffde56a8729f3e4264d4d/src/infrastructure/auth) | Dispatch, delivery exceptions, wallet and operational inbox | Manifest, dashboard, statement pages, review holds, custody, lost-response checks and persistent activity reads |
| [Driver](https://github.com/Greenwebb/nwc-driver/tree/3da93d6bd1fc0fee04581d42e6ee632eae2e32a1/src/infrastructure/auth) | Dispatch, delivery exceptions, wallet and operational inbox | Manifest, dashboard, statement pages, review holds, custody, lost-response checks and persistent activity reads |

### Invoice recovery · 31 December 2026

[Customer recovery contract](https://github.com/georgemunganga/new-world-cargo-mobile/blob/2122efaac2e0a861ca694bbf38f2d0542d429179/docs/nwc/payment-recovery.md). The latest Agent and Driver changes are documentation only. Customer stores the original UUID before POST and checks the same invoice after an interruption. Keep both the Idempotency-Key header and idempotencyKey body field identical when sending both. Existing single-key clients retain their original contract.

Apply the [canonical alias migration and legacy reconciliation](mobile-payment-recovery.md) before switching code. GET /api/v1/payments/invoices/{invoice}/requests/{requestKey} accepts a UUID. On staging use a lowercase UUID without query parameters. The original key and subsequent keys deduplicated against an unresolved intent return the same owned intent. The server verifies current shipment ownership and can refresh provider status. It never submits a collection on GET. A missing association returns null. Stay pending and refer it to Finance, including older requests without an alias. Never retry collection automatically. Preserve the alias table on rollback. The latest-intent endpoint remains for older apps.

The replay uses an in-memory marker and Laravel's processing response. Validate SecureStore, simultaneous submissions on MariaDB, interrupted mobile sessions, successful invoice reconciliation and both operator float flows before release. Local delivery quote acceptance also needs [ZMW client support](../deploy/routing/README.md).

### Customer transport review · 402474b1

The [upload change](https://github.com/georgemunganga/new-world-cargo-mobile/blob/402474b1fe60b91a3499b961e1ed3c843688c95b/docs/nwc/upload-security.md) restricts portal credentials to the configured HTTPS origin. It changes transport, upload policy and QA configuration. The pinned replay files and operator apps are unchanged. The earlier fixture replay does not validate this transport.

Staging uses the local portal disk. FileController returns requiresPortalAuth=true with a same-origin content URL. Send the mobile bearer and current session CSRF token on all three steps. POST files/upload-intents with JSON, PUT files/{uuid}/content with the exact bytes and declared Content-Type, then POST files/{uuid}/complete. Use canonical lowercase UUIDs without query strings. The gateway admits only these upload methods and returns Laravel JSON 401 when the customer token is missing. Profile changes and file downloads retain their independent access rules.

Images must be JPEG, PNG or WebP. Evidence can also be PDF. Maximum size is 5 MiB for photos and 20 MiB for evidence. Incomplete bodies and type mismatches are rejected. A repeated completion returns the same record without advancing its revision. HTTP 202 indicates scan_pending and does not certify malware scanning. Test a signed-in device on the installed build before release. Never send portal credentials to storage or forward them across redirects.

### Phase 12 interrupted delivery recovery

The replay harness runs each app's recovery service with in-memory device storage and Laravel fixtures for signed and manual pricing. It simulates a lost response after each acceptance, collection, release, receipt, presentation and customer confirmation. The next service instance can inspect the reminder without another POST. Switching accounts hides it. Clearing it requires a checked record and explicit acknowledgement.

Customer now checks the exact owner confirmation using the saved assignment and original revision. The replay covers the exact response and fallback in batch and single-record checks. A 404 permits a read-only dashboard and shipment proof check. Shipment evidence alone cannot verify an assignment. Both operators support batch activity review, incident reports and authorized return offers. Device acceptance remains open.

### Local checks across the four repositories

Run `python3 scripts/check-mobile-contracts.py --git` to read the three exact remote branch heads using your existing Git credentials. This leaves checkouts untouched. Exit 1 requests a review. Exit 2 means verification failed. Neither exit code authorizes updating the pins automatically.

Run `python3 scripts/replay-mobile-contracts.py` in a disposable checkout with Laravel dependencies, SQLite, the themes directory and Node 22.16 or newer. Use sibling directories named `staging-customer`, `staging-agent` and `staging-driver` or pass `--customer`, `--agent` and `--driver` paths. It verifies adapter hashes, uses an in-memory database, exports test responses into a temporary directory and runs the adapter replay. No device or remote API is needed.

### Staging screen integration

The default replay covers Customer account matching and the operator review display using the same staging revisions as the remote check.

The native home screen keeps interrupted attempts visible even when the pending list is empty. A missing assignment receipt leaves the attempt unresolved. Clearing a reminder requires a separate decision and never submits a confirmation. Verify secure storage and the review dialog on a physical device before release.

### Selected delivery pin

The authenticated Driver current-stop response may include `currentStop.bookingPin` with shipmentId, latitude and longitude. Only the selecting device receives it for an in-transit delivery with a matching accepted local booking, submitted portal draft, unchanged address and no open incident. This is the customer's pin. It does not certify road access or truck clearance. Older apps can ignore the field. Missing data leaves address-based handling available.

### Conversation checks

The replay also checks conversation history and private read receipts for Customer, Driver and Agent against Laravel responses. These tests exercise the adapters independently of the screens.

### Delivery conversations

The three Phase 9 and 10 clients use the [assignment conversation API](mobile-conversations.md). The service supports sending, acknowledging displayed receipts and refreshing in the foreground. Use the assignment ID from the conversation list. Keep one watcher per active view and stop it on exit or account change. A refresh hint alone never marks messages read.

The two conversation test suites in each app passed with simulated transports (21 tests per app). These checks are separate from the Laravel fixture replay below. Screen integration and physical-device verification remain open. On staging, send once and check for a single copy across all three roles. Read it on a second device using the same account and grant, then resume the first device. Confirm its count updates while other participants retain their own unread state. Revoke the grant during refresh and confirm the screen clears.

### Customer checkout

Use the Customer bearer session and `X-NWC-Mobile-Client: 1`. Include the session's `X-CSRF-Token` for writes. The mobile header only selects the client format. Laravel checks ownership against the authenticated customer.

* POST `/api/v1/payment-methods` takes `method=mobile`, `provider` (MTN, Airtel or Zamtel) and `phone` (plus sign and twelve digits, first digit nonzero). Expect 201 and a single object in `data`. The server masks the display detail and encrypts the phone and provider. Use the structured fields for prefill. Never log the body or cache the response.
* GET the same path for a `data` array with string IDs. Older records may lack phone and provider. Prompt for details again when missing. Never parse display text into a phone number.
* PATCH `/api/v1/payment-methods/{id}/default` returns the updated list. DELETE `/api/v1/payment-methods/{id}` returns 204 and clears encrypted details. Unknown, archived or inaccessible methods return 404 on mutation.
* Handle 419 by refreshing the session and 422 by correcting input. Saving a method authorizes no payment. Invoice collection retains its own network, amount and number checks.

### Payment recovery and statements

Customer checks the latest attempt when reopening a bill and requires a matching string invoiceId. A missing or mismatched reference must never be treated as permission to collect again. Both operator apps now read pendingPurchase and reviewPurchases, suppress additional purchases on hold and use nextBefore for older entries. Keep integer statement IDs and amounts, and preserve the separate pending and review responses for older builds. A settlement approval alone does not confirm an external transfer. See [Phase 3](mobile-phase-3.md) and [the Phase 4 rehearsal](mobile-phase-4.md).

### Dispatch recovery

Each operator adapter now imports `delivery-exceptions.js` alongside `dispatch.js`. Include both files in the private replay directory. After a lost action response, read `GET /api/v1/mobile/{role}/activity?after=0` using the original role session. Continue with the returned cursor. Confirm the original action only when the assignment ID, next revision, actor, action, expected state and nonempty receipt match. A later assignment for the same shipment cannot prove an earlier action.

The operator exception command still prepares a draft after reading the manifest. The separate incident command now supports confirmed reports and tender scans with a fresh manifest and a stop-sharing callback. The Customer adapter recovers an uncertain support submission only on a single matching active case. See [Phase 5](mobile-phase-5.md) and [NWC-owned records and notifications](mobile-phase-7.md). These checks cover source and simulated transport. Physical device behavior remains outstanding.

## Repeat for each mobile-facing backend change

1. Run `python3 scripts/check-mobile-contracts.py` before development and immediately before pushing. Use read-only GitHub access through GH_TOKEN or GITHUB_TOKEN. Alternatively fetch the three current branch commits through the GitHub connector, write a temporary JSON object keyed by customer, agent and driver with full commit SHAs and pass `--heads /path/to/fresh.json`. Fetch again for each check.
2. Exit 0 means the three commits match. Exit 1 prints comparison links for changes. Exit 2 means at least one source is unverified. Read the diff and relevant call sites, including transport headers, route prefixes, validators, null handling, retry and persistence behavior. Check for older installed clients. Record any gaps for the mobile developer.
3. After review, update the links here and the revisions in [clients.json](../tests/mobile/clients.json). The file hashes use SHA-256 of UTF-8 source with LF endings and trailing whitespace removed. Update affected hashes only after inspecting changed code. No mobile code or GitHub token belongs in the backend tree.
4. Put the reviewed source trees under a private temporary directory as customer/, agent/ and driver/ with the paths from clients.json. Run the following in a disposable Laravel test environment with Node 22.16+. The harness uses the reviewed source and mocks the transport. It does not test device storage, networking, payments or OTA delivery.

```sh
export NWC_MOBILE_FIXTURES="$private_dir/fixtures.json"
vendor/bin/phpunit --filter 'test_incident_review_projection|test_native_booking_enters_staff_review|test_mobile_saved_methods_and_operator_contracts|PortalSavedMethodTest|test_phase_three_customer_wallet_is_read_only_and_checkout_is_price_bound|test_float_top_up_mismatch_cannot_create_credit|test_mobile_conversation_adapter_replay|test_booking_pin_is_scoped_to_the_active_driver_stop' &&
node tests/mobile/adapters.cjs "$private_dir" "$NWC_MOBILE_FIXTURES"
python3 -B tests/scripts/test_mobile_contracts.py
python3 -B tests/scripts/test_staging_auth.py
```

Run the broader regression suite for the touched modules. Confirm staging routing separately. Delete temporary files after verification.

### Local delivery preview for manual pricing

The optional numeric field `data.breakdown.estimatedTotal` uses the existing local tariff and configured distance provider. Customer 4323ec5 displays it as an estimate only for pending server quotes with a zero total. The signed amount, approval process and invoice remain unchanged. Older clients continue to see pending pricing. The operator wallet clients in Agent ea6dc64 and Driver 334b2fd do not call the customer quote endpoint.

Deploy the updated booking quote controller to staging through the normal manual release process. No migration or pricing mode change is required. Check the configured currency, positive local base fee, distance and vehicle rates in mobile pricing settings. If the fee is missing, the route provider fails or the road quote limit is reached, manual bookings remain available without an estimate. With advance pricing enabled the existing signed price takes precedence.

Verify with a customer session and two covered pins. Check that changing vehicles applies the configured fee, changing the client distance does not override server distance, and the estimate never enters an invoice. Verify the older client response before rollout.
