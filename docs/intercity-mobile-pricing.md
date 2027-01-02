# City-to-City staging checks

Before rolling out the customer build, verify the approved tariff in Shipment settings under Fees and Mobile pricing. This change does not seed prices or enable routes.

- Check the currency and a positive default base fee for address bookings. Check the per-kg and per-km values. A zero rate turns off that component. The existing calculator uses straight-line km.
- For collection between two branches, enable each supported direction with its own positive base fee. Check overrides, including fragile and container handling. A disabled direction must remain unavailable.
- Check the collection and door delivery adjustments in the service configuration. Fragile and container fees apply once per shipment. Weight is packed kg per item times quantity. The illustrations are editable estimates, not tariff bands.
- Deploy the staging branch with the updated customer client. Earlier clients that omit weights or send a manual City-to-City request will need to update. No migration is required.
- On the TECNO, use Lusaka to Kitwe if enabled. Compare one 5 kg parcel with two. Verify the difference against the per-kg rate. Toggle fragile and compare the difference with its fee. Select the shipping container and confirm the old weight clears. Enter the loaded weight. Check the price before contacts and again on review. Do not submit a live order.
- Repeat for door delivery. Test a disabled branch pair and an expired price. Neither should allow confirmation without a fresh signed price.

## Staging checks for all three services

Deploy integration/nwc-production-access to staging and refresh the application's cached configuration using the normal deployment process. No new migration or customer release is required for the onward address fix. Keep the shared mobile currency in ZMW for domestic bookings.

1. Verify the Local Delivery base fee and per-km rate, vehicle fees and route provider. Request a price between two Lusaka pins and change the destination. Check the amount in kwacha changes with the route when the distance rate is positive.
2. Verify City-to-City as above, including Lusaka to Kitwe in the enabled direction. Require a positive signed amount. A missing rate or disabled lane must not appear as a free delivery.
3. Verify an enabled international origin to Zambia receiving branch for both air and sea. Check the effective dates, billing service, cargo category, weight or volume units and a valid exchange rate to USD. Where billing rate cards are absent, check the mobile origin and receiving branch rates by method. Do not change the shared domestic currency to force USD.
4. Compare collection with onward delivery to a valid Lusaka pin and to an intercity street address. Verify the relevant domestic leg is included before conversion. Check the displayed USD price after changing kg or dimensions. An unavailable verified tariff may still use the international quote request flow.
5. Verify advance pricing is enabled for Local Delivery and International if the amount is intended to be binding at submission. Otherwise their estimates are advisory. End the phone checks at review.

### General-cargo estimates on staging

When disabled reference cards coexist with an enabled mobile route, staging may list the reviewed card IDs in NWC_STAGING_IMPORT_REFERENCE_IDS (comma-separated, no spaces). All cards for the method and lane must be listed, inactive and unavailable for booking. A new or activated card restores the standard rate-card checks. Remove the setting to disable the exception.

This option applies only to general cargo in manual import pricing mode. The normal mobile route, currency and exchange-rate checks still apply. The customer preview is returned in breakdown.estimatedTotal in USD. The amount due remains zero pending staff review. Specialized cargo, binding quotes and production keep their existing rate-card requirements.
