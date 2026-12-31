# Staging source differences · 31 December 2026

[Release audit](nwc-platform-audit.md) · Laravel b685e6e8

Byte comparison of PHP files under app, config, Modules, database/migrations, routes and resources/views, plus composer.lock. All 1,719 tracked paths were present. This inventory excludes environment files, data, secrets, compiled assets, infrastructure and dependencies. A difference alone does not establish which copy is correct. Reconcile ownership before deployment.

## Different contents (28)

- `Modules/Cargo/Entities/Shipment.php`
- `Modules/Cargo/Http/Controllers/ShipmentController.php`
- `Modules/Cargo/Http/DataTables/ShipmentsDataTable.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/edit.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/editor/s-table.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/editor/table.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/import-preview.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/index.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/show.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/_partials/print-receipt.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/_partials/shipment-client-details.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/columns/actions.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/show.blade.php`
- `app/Http/Controllers/Api/ConsignmentController.php`
- `app/Http/Controllers/ConsignmentController.php`
- `app/Http/Controllers/ConsignmentImportController.php`
- `app/Jobs/SendOutboundMessage.php`
- `app/Models/Consignment.php`
- `app/Providers/AppServiceProvider.php`
- `app/Providers/AuthServiceProvider.php`
- `app/Services/AdminGlobalSearch.php`
- `app/Services/ShipmentImportHistory.php`
- `config/database.php`
- `config/messaging.php`
- `config/mobile_staging.php`
- `config/services.php`
- `routes/api.php`
- `routes/web.php`

## Present only on staging in this comparison (24)

- `Modules/Cargo/Resources/views/adminLte/pages/consignments/editor/storage-balance.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/editor/warehouse-status-feed.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/editor/warehouse-status.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/consignments/pending-parcels.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/_partials/receiving-warehouse.blade.php`
- `Modules/Cargo/Resources/views/adminLte/pages/shipments/_partials/storage-fees.blade.php`
- `app/Console/Commands/SendStorageReminders.php`
- `app/Http/Controllers/Api/WarehousePaymentController.php`
- `app/Http/Controllers/Api/WarehouseReceiptController.php`
- `app/Http/Controllers/PendingParcelContactController.php`
- `app/Http/Controllers/ShipmentStoragePaymentController.php`
- `app/Providers/BootstrapModuleRepository.php`
- `app/Services/PendingParcelContact.php`
- `app/Services/StorageReminders.php`
- `app/Services/WarehouseFreightPayment.php`
- `app/Services/WarehouseStorageFees.php`
- `app/Support/WmsParcelCategory.php`
- `database/migrations/2026_12_21_000001_add_pending_contact_to_shipments.php`
- `database/migrations/2026_12_21_000002_create_consignment_pending_parcel_access_table.php`
- `database/migrations/2026_12_22_000003_add_warehouse_receipt_date_to_shipments.php`
- `database/migrations/2026_12_24_000001_allow_full_unicode_in_package_descriptions.php`
- `database/migrations/2026_12_26_000001_create_shipment_storage_payments.php`
- `database/migrations/2026_12_26_000002_create_shipment_storage_reminders.php`
- `database/migrations/2026_12_27_000001_add_receiving_warehouse_to_shipments.php`
