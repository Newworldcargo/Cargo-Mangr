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
