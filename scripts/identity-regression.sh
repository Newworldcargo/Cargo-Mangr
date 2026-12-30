#!/usr/bin/env bash
# Run in a development checkout with Composer dev dependencies installed.
set -euo pipefail
cd "$(dirname "$0")/.."
if [[ -f .env || -L .env || -f bootstrap/cache/config.testing.php ]]; then
    echo "Use an isolated checkout without a live .env or cached testing configuration." >&2
    exit 2
fi
php_bin="${PHP_BIN:-php}"
"$php_bin" -r 'if (!extension_loaded("pdo_sqlite")) {fwrite(STDERR,"Enable pdo_sqlite for the test PHP binary.\n"); exit(2);}'
export APP_ENV=testing APP_CONFIG_CACHE=bootstrap/cache/config.testing.php
export DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_CONNECTION_SECOND=sqlite DB_DATABASE_SECOND=:memory:
export CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_DRIVER=array MAIL_MAILER=array
export INSTALLATION=true NWC_REPORTS_LIVE_UAT=0 NWC_SALES_LIVE_UAT=0
APP_KEY="base64:$("$php_bin" -r 'echo base64_encode(random_bytes(32));')"
export APP_KEY
case "${1:-}" in
    --full) exec "$php_bin" vendor/bin/phpunit --verbose ;;
    '') exec "$php_bin" vendor/bin/phpunit --filter 'CustomerProfileLoginTest|PortalAccountRecoveryTest|AccountOtpDeliveryTest|MobileApplicationTest|MobileAccessTest|MobileIdentityTest|MobileOperationsTest|SharedIdentityTest|MobileStagingTest|ShipmentDispatchTest|CustomerPortalApiTest|AdminGlobalSearchTest|ConsignmentCustomerMatcherTest|ImportStaffPhoneGuardTest' ;;
    *) echo 'Usage: scripts/identity-regression.sh [--full]' >&2; exit 2 ;;
esac
