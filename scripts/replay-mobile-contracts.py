"""Replay in-memory Laravel responses through the reviewed mobile clients."""
import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
FILTER = '|'.join([
    'test_native_booking_enters_staff_review', 'test_mobile_saved_methods_and_operator_contracts',
    'PortalSavedMethodTest', 'test_phase_three_customer_wallet_is_read_only_and_checkout_is_price_bound',
    'test_float_top_up_mismatch_cannot_create_credit', 'test_mobile_conversation_adapter_replay',
    'test_booking_pin_is_scoped_to_the_active_driver_stop', 'test_incident_review_projection', 'test_branch_count_',
    'test_customer_confirmation_lookup_requires_exact_owned_transition',
])


def stage_sources(clients, paths, target):
    for role, client in clients.items():
        for name, expected in client['files'].items():
            source = (paths[role] / name).read_text(encoding='utf8').rstrip()
            if hashlib.sha256(source.encode()).hexdigest() != expected:
                raise ValueError(f'Review changed {role} file {name} before replay')
            dest = target / role / name
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(source.encode())


def main():
    clients = json.loads((ROOT / 'tests/mobile/clients.json').read_text(encoding='utf8'))
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--integration', action='store_true',
                        help='Exercise the reviewed local integration adapters')
    for role in clients:
        parser.add_argument('--' + role, type=Path, default=ROOT.parent / ('staging-' + role))
    paths = vars(parser.parse_args())
    integration = paths.pop('integration')
    if integration:
        overrides = json.loads((ROOT / 'tests/mobile/integration-adapters.json').read_text(encoding='utf8'))
        for role, files in overrides.items():
            clients[role]['files'].update(files)
    with tempfile.TemporaryDirectory(prefix='nwc-contracts-') as folder:
        target = Path(folder)
        stage_sources(clients, paths, target)
        fixture = target / 'fixtures.json'
        env = dict(os.environ, APP_ENV='testing', INSTALLATION='true', DB_CONNECTION='sqlite', DB_DATABASE=':memory:',
                   VIEW_COMPILED_PATH=str(target), APP_URL='https://staging.newworldcargo.com',
                   DATABASE_URL='', DB_URL='', APP_CONFIG_CACHE=str(target / 'config.php'),
                   APP_KEY='base64:' + base64.b64encode(os.urandom(32)).decode(),
                   NWC_MOBILE_FIXTURES=str(fixture), MAIL_MAILER='array', QUEUE_CONNECTION='sync',
                   CACHE_DRIVER='array', SESSION_DRIVER='array')
        subprocess.run(['php', 'vendor/phpunit/phpunit/phpunit', '--filter', FILTER],
                       cwd=ROOT, env=env, check=True)
        flags = ['--integration'] if integration else []
        subprocess.run(['node', 'tests/mobile/adapters.cjs', str(target), str(fixture), *flags],
                       cwd=ROOT, check=True)


if __name__ == '__main__':
    main()
