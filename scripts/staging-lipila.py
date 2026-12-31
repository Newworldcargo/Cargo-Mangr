"""Private VPS setup for live mobile-money collections on NWC staging."""
import argparse
import base64
import getpass
import fcntl
import os
from pathlib import Path
import pwd
import re
import subprocess
import sys
import tempfile
import warnings

APP = Path('/srv/nwc-staging/app')
ENV = Path('/srv/nwc-staging/shared/.env')
PREFIX = 'NWC_LIPILA_LIVE_'
PROBE = r"""
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging') || $app->configurationIsCached() || config('app.debug')
    || config('app.url') !== 'https://staging.newworldcargo.com'
    || config('database.connections.'.config('database.default').'.database') !== 'nwc_stage_full_20261229'
    || config('lipila.base_url') !== 'https://api.lipila.dev' || config('lipila.enabled')
    || config('lipila.callback_url') !== 'https://staging.newworldcargo.com/api/v1/payments/lipila/webhook'
    || config('lipila.secret_key') || config('lipila.webhook_secret')
    || config('customerportalapi.payment_provider') !== 'lipila'
    || !Illuminate\Support\Facades\Schema::hasTable('staging_live_collections')) exit(2);
$gateway = Modules\CustomerPortalApi\Services\StagingCollection::forUser('customer', 1);
if (!$gateway) { echo 'inactive'; exit; }
if (!$gateway->configured()) exit(3);
echo $gateway->ready() ? 'enabled' : 'paused';
"""


def probe():
    result = subprocess.run(['php8.3', '-r', PROBE], cwd=APP, stdin=subprocess.DEVNULL,
                            text=True, capture_output=True, timeout=20)
    if result.returncode or result.stdout not in ('inactive', 'enabled', 'paused'):
        raise ValueError
    return result.stdout


def write_env(contents):
    with tempfile.NamedTemporaryFile(dir=ENV.parent, delete=False) as handle:
        temp = Path(handle.name)
        try:
            handle.write(contents)
            handle.flush()
            os.fsync(handle.fileno())
            os.replace(temp, ENV)
        finally:
            temp.unlink(missing_ok=True)


def required(pattern, value):
    if not re.fullmatch(pattern, value):
        raise ValueError
    return value


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['status', 'enable', 'pause', 'resume', 'rotate'])
    args = parser.parse_args()
    if (os.geteuid() != pwd.getpwnam('nwc-staging').pw_uid or ENV.resolve() != ENV
            or (APP / '.env').resolve() != ENV or ENV.stat().st_mode & 0o077):
        raise ValueError
    with ENV.open('rb') as guard:
        fcntl.flock(guard, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if not os.path.samestat(os.fstat(guard.fileno()), ENV.stat()):
            raise ValueError
        change(args.action)


def change(action):
    original = ENV.read_bytes()
    state = probe()
    if action == 'status':
        print('Live mobile collections', state)
        return
    if action in ('pause', 'resume'):
        if state != ('enabled' if action == 'pause' else 'paused'):
            raise ValueError
        expected = 'paused' if action == 'pause' else 'enabled'
        updated = re.sub(rb"(?m)^NWC_LIPILA_LIVE_ENABLED=.*$",
                         b"NWC_LIPILA_LIVE_ENABLED=" + (b"false" if action == 'pause' else b"true"), original)
    else:
        if not sys.stdin.isatty():
            sys.exit('STOP use a private terminal')
        if action == 'enable' and (state != 'inactive' or PREFIX.encode() in original):
            raise ValueError
        if action == 'rotate' and state != 'paused':
            raise ValueError
        warnings.simplefilter('error', getpass.GetPassWarning)
        key = required(r'(?i)lsk[a-z0-9_-]{16,200}', getpass.getpass('Live API key > ').strip())
        secret = getpass.getpass('Webhook secret > ').strip()
        if len(base64.b64decode(secret, validate=True)) != 32:
            raise ValueError
        expected = 'enabled' if action == 'enable' else 'paused'
        cleaned = re.sub(rb'(?m)^NWC_LIPILA_LIVE_(API_KEY|WEBHOOK_SECRET|ENABLED)=.*\n?', b'', original)
        updated = cleaned + b'\n' + (f"{PREFIX}ENABLED={str(expected == 'enabled').lower()}\n"
            f"{PREFIX}API_KEY='{key}'\n{PREFIX}WEBHOOK_SECRET='{secret}'\n").encode()
    if ENV.read_bytes() != original:
        raise ValueError
    write_env(updated)
    try:
        if probe() != expected:
            raise ValueError
    except BaseException:
        if ENV.read_bytes() == updated:
            write_env(original)
        raise
    print('Live mobile collections', expected)


if __name__ == '__main__':
    try:
        main()
    except (ValueError, KeyError, OSError, EOFError, subprocess.SubprocessError, getpass.GetPassWarning):
        sys.exit('STOP check VPS environment, current state and credential formats')
