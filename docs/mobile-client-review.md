# Mobile API compatibility

## Reviewed staging clients

All three use `feature/mobile-staging-api`. These revisions describe GitHub source. An installed build or OTA may be older.

| App | Source reviewed | Tested with Laravel fixtures |
| --- | --- | --- |
| [Customer](https://github.com/georgemunganga/new-world-cargo-mobile/tree/24b89f16ed2851a038355d00ad0c2f780676658f/src/infrastructure/laravel) | Dashboard, bookings, billing, saved-method form and checkout state | Dashboard, invoice recovery, receipt replay, payer reset, save, list, set default, remove |
| [Agent](https://github.com/Greenwebb/ncw-agents/tree/ee2c5784ab504b4466ec2827e82489e5acbe25b5/src/infrastructure/auth) | Dispatch, wallet and work dashboard | Offer manifest, dashboard, wallet pagination, review hold, custody actions |
| [Driver](https://github.com/Greenwebb/nwc-driver/tree/6b3e850c981f22c1c8633c8ec1a39d5cb28f9c23/src/infrastructure/auth) | Dispatch, wallet and work dashboard | Offer manifest, dashboard, wallet pagination, review hold, custody actions |

### Customer checkout

Use the Customer bearer session and `X-NWC-Mobile-Client: 1`. Include the session's `X-CSRF-Token` for writes. The mobile header only selects the client format. Laravel checks ownership against the authenticated customer.

* POST `/api/v1/payment-methods` takes `method=mobile`, `provider` (MTN, Airtel or Zamtel) and `phone` (plus sign and twelve digits, first digit nonzero). Expect 201 and a single object in `data`. The server masks the display detail and encrypts the phone and provider. Use the structured fields for prefill. Never log the body or cache the response.
* GET the same path for a `data` array with string IDs. Older records may lack phone and provider. Prompt for details again when missing. Never parse display text into a phone number.
* PATCH `/api/v1/payment-methods/{id}/default` returns the updated list. DELETE `/api/v1/payment-methods/{id}` returns 204 and clears encrypted details. Unknown, archived or inaccessible methods return 404 on mutation.
* Handle 419 by refreshing the session and 422 by correcting input. Saving a method authorizes no payment. Invoice collection retains its own network, amount and number checks.

### Payment recovery and statements

Customer checks the latest attempt when reopening a bill and requires a matching string invoiceId. A missing or mismatched reference must never be treated as permission to collect again. Both operator apps now read pendingPurchase and reviewPurchases, suppress additional purchases on hold and use nextBefore for older entries. Keep integer statement IDs and amounts, and preserve the separate pending and review responses for older builds. A settlement approval alone does not confirm an external transfer. See [Phase 3](mobile-phase-3.md) and [the Phase 4 rehearsal](mobile-phase-4.md).

## Repeat for each mobile-facing backend change

1. Run `python3 scripts/check-mobile-contracts.py` before development and immediately before pushing. Use read-only GitHub access through GH_TOKEN or GITHUB_TOKEN. Alternatively fetch the three current branch commits through the GitHub connector, write a temporary JSON object keyed by customer, agent and driver with full commit SHAs and pass `--heads /path/to/fresh.json`. Fetch again for each check.
2. Exit 0 means the three commits match. Exit 1 prints comparison links for changes. Exit 2 means at least one source is unverified. Read the diff and relevant call sites, including transport headers, route prefixes, validators, null handling, retry and persistence behavior. Check for older installed clients. Record any gaps for the mobile developer.
3. After review, update the links here and the revisions in [clients.json](../tests/mobile/clients.json). The file hashes use SHA-256 of UTF-8 source with LF endings and trailing whitespace removed. Update affected hashes only after inspecting changed code. No mobile code or GitHub token belongs in the backend tree.
4. Put the reviewed source trees under a private temporary directory as customer/, agent/ and driver/ with the paths from clients.json. Run the following in a disposable Laravel test environment with Node 22.16+. The harness uses the reviewed source and mocks the transport. It does not test device storage, networking, payments or OTA delivery.

```sh
export NWC_MOBILE_FIXTURES="$private_dir/fixtures.json"
vendor/bin/phpunit --filter 'test_native_booking_enters_staff_review|test_mobile_saved_methods_and_operator_contracts|PortalSavedMethodTest|test_phase_three_customer_wallet_is_read_only_and_checkout_is_price_bound|test_float_top_up_mismatch_cannot_create_credit' &&
node tests/mobile/adapters.cjs "$private_dir" "$NWC_MOBILE_FIXTURES"
python3 -B tests/scripts/test_mobile_contracts.py
python3 -B tests/scripts/test_staging_auth.py
```

Run the broader regression suite for the touched modules. Confirm staging routing separately. Delete temporary files after verification.
