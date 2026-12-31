# Staging reconciliation · 31 December 2026

The [audit inventory](nwc-stage-differences.md) describes the earlier mobile branch. The candidate at 22d147c7 reapplies the 58 application files from the local transfer commit 72dcf379 on de11588f. Both route merges and all 56 other files match staging byte for byte. This includes the seven warehouse migrations, the import JavaScript and the existing Docker definitions. No database or credentials were imported.

## Repeat the comparison

Run from the candidate Git checkout. Use a clean committed revision. The check compares Git objects with files in the supplied unpacked release and reports paths only.

~~~sh
python3 scripts/check-release-tree.py /path/to/unpacked-release
python3 scripts/check-release-tree.py /srv/nwc-staging/app
~~~

The scope includes PHP in app, config, Modules, database/migrations, routes and resources/views, plus composer.lock and public/js/consignment-import-customers.js. Review deployment files, built assets, runtime configuration and external services separately. The comparison deliberately reports missing, changed, linked and unexpected files. It does not repair or delete anything.

The old mobile tree showed 24 extra and 29 changed files including JavaScript. A clean candidate archive passed all 1,744 paths. The current staging comparison stops on exactly one path, config/mobile_staging.php. The candidate preserves the optional NWC_STAGING_DRIVER_DELIVERY_USER_ID setting, absent from the staged PHP file and unset in the staging environment. With no override, Driver lookup continues to require a current grant and an accepted assignment. Keep the optional single-driver pilot disabled during promotion. Re-run after deploying an approved candidate and require zero differences.

## Release gates

1. Preserve existing route permissions and WMS credentials. Run WarehouseReleaseTest alongside the mobile access and dispatch suites. Run staff browser acceptance for consignment edits, receipts, pending contacts, storage payment, freight verification, sales and reports.
2. On a disposable MariaDB restore, rehearse migration and rollback. Check legacy columns, utf8mb4 descriptions and index build time. Never roll back previously applied warehouse tables to undo an application change. Use a compatible prior application artifact and a verified recovery point.
3. Keep the active release intact while testing. Do not copy staging environment, QA credentials or live payment configuration into another environment. The imported Docker definitions reference the existing admin environment. Do not run them against staging.
4. Sign off on a candidate built from Git. Verify actual route, auth, schema and provider checks against that release before switching traffic. Keep production gates in the [platform audit](nwc-platform-audit.md) open until resolved separately.
