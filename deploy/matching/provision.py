"""One-time staging setup. Never overwrite an existing credential set."""
import json
import os
from pathlib import Path
import pwd
import secrets

os.umask(0o077)
account = pwd.getpwnam('nwc-staging')
root = Path('/etc/nwc-staging-matching')
root.mkdir(mode=0o750, exist_ok=False)
os.chown(root, 0, account.pw_gid)
os.chmod(root, 0o750)
principals = []
for tenant in ('nwc_stage', 'nwc_rehearsal'):
    client = {'tenant': tenant}
    for name, permissions in {
        'planner': ['routes.create', 'routes.read', 'plans.read', 'fleet.plan'],
        'fleet': ['resources.write'],
        'roster': ['shifts.read', 'shifts.write'],
    }.items():
        token = secrets.token_hex(32)
        principals.append({'tenant': tenant, 'id': name, 'permissions': permissions,
                           'dispatcher': name == 'roster', 'keys': [{'token': token}]})
        client[name] = token
    path = root / (tenant + '.json')
    path.write_text(json.dumps(client))
    os.chown(path, 0, account.pw_gid)
    path.chmod(0o640)
(root / 'principals.json').write_text(json.dumps(principals))
