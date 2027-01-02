# City-to-City staging checks

Before rolling out the customer build, verify the approved tariff in Shipment settings under Fees and Mobile pricing. This change does not seed prices or enable routes.

- Check the currency and a positive default base fee for address bookings. Check the per-kg and per-km values. A zero rate turns off that component. The existing calculator uses straight-line km.
- For collection between two branches, enable each supported direction with its own positive base fee. Check overrides, including fragile and container handling. A disabled direction must remain unavailable.
- Check the collection and door delivery adjustments in the service configuration. Fragile and container fees apply once per shipment. Weight is packed kg per item times quantity. The illustrations are editable estimates, not tariff bands.
- Deploy the staging branch with the updated customer client. Earlier clients that omit weights or send a manual City-to-City request will need to update. No migration is required.
- On the TECNO, use Lusaka to Kitwe if enabled. Compare one 5 kg parcel with two. Verify the difference against the per-kg rate. Toggle fragile and compare the difference with its fee. Select the shipping container and confirm the old weight clears. Enter the loaded weight. Check the price before contacts and again on review. Do not submit a live order.
- Repeat for door delivery. Test a disabled branch pair and an expired price. Neither should allow confirmation without a fresh signed price.
