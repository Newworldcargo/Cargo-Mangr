"""Install scoped scenario keys for the isolated Go rehearsal tenant only, as root."""
import json
import os
from pathlib import Path
import secrets

os.umask(0o077)
root = Path('/etc/nwc-staging-matching')
registry = root / 'principals.json'
client = root / 'nwc_rehearsal.json'
entries = json.loads(registry.read_text())
keys = json.loads(client.read_text())
scopes = {
    'delivery': ['demands.create', 'demands.read', 'offers.respond', 'custody.write', 'demands.cancel'],
    'receipts': ['routes.ack', 'handovers.write'],
    'control': ['routes.manage'],
}
if keys.get('tenant') != 'nwc_rehearsal' or set(scopes).intersection(keys) or any(
        p['id'] in scopes and p['tenant'] == 'nwc_rehearsal' for p in entries):
    raise SystemExit('Check existing rehearsal credentials before proceeding')
for name, permissions in scopes.items():
    keys[name] = secrets.token_hex(32)
    entries.append(dict(tenant='nwc_rehearsal', id=name, permissions=permissions,
                        dispatcher=name == 'control', keys=[dict(token=keys[name])]))
for path, value in [(registry, entries), (client, keys)]:
    temp = path.with_suffix('.next')
    with temp.open('x') as out:
        json.dump(value, out)
    os.chown(temp, 0, path.stat().st_gid)
    temp.chmod(path.stat().st_mode & 0o640)
    temp.replace(path)
