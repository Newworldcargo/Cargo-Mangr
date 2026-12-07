#!/bin/sh
set -eu

base=/home/newworldcargo/web/vsdc.newworldcargo.com
failed=0
check_file() {
    if [ ! -s "$1" ]; then printf 'MISSING: %s\n' "$1"; failed=1; fi
}

if command -v java >/dev/null 2>&1; then java -version; else printf 'MISSING: approved Java runtime\n'; failed=1; fi
if ! id nwc-vsdc >/dev/null 2>&1; then printf 'MISSING: dedicated nwc-vsdc service account\n'; failed=1; fi
check_file "$base/current/vsdc.jar"
check_file "$base/config/sandbox.properties"
check_file "$base/config/SANDBOX_VERIFIED"
if [ -f "$base/current/vsdc.jar" ]; then sha256sum "$base/current/vsdc.jar"; fi
if ss -H -ltn 'sport = :8099' | grep -q .; then
    printf 'BLOCKED: port 8099 is already in use; inspect before deployment\n'; failed=1
fi
if [ "$failed" -ne 0 ]; then exit 1; fi
printf 'Prerequisites present. Verify vendor checksum, sandbox endpoints, filesystem permissions and database before starting.\n'
