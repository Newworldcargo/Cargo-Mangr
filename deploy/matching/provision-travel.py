"""Add read-only road queries without changing existing dispatch permissions."""
import json
import os
from pathlib import Path
import secrets
import tempfile

os.umask(0o077)


def provision(directory):
    registry = directory / 'principals.json'
    entries = json.loads(registry.read_text())
    changes = {}
    for tenant in ('nwc_stage', 'nwc_rehearsal'):
        path = directory / (tenant + '.json')
        client = json.loads(path.read_text())
        if client.get('tenant') != tenant:
            raise ValueError('Unexpected tenant')
        existing = [row for row in entries if row['tenant'] == tenant and row['id'] == 'travel']
        if existing or 'travel' in client:
            if len(existing) != 1 or existing[0]['permissions'] != ['travel.read'] or existing[0].get('dispatcher') or not client.get('travel') or existing[0]['keys'] != [{'token': client['travel']}]:
                raise ValueError('Review existing travel credentials before changing them')
            continue
        client['travel'] = secrets.token_hex(32)
        entries.append(dict(tenant=tenant, id='travel', permissions=['travel.read'],
                            keys=[dict(token=client['travel'])]))
        changes[path] = client
    if not changes:
        return
    changes[registry] = entries
    for path, data in changes.items():
        stat = path.stat()
        with tempfile.NamedTemporaryFile('w', dir=directory, delete=False) as out:
            json.dump(data, out)
            os.fchown(out.fileno(), stat.st_uid, stat.st_gid)
            os.fchmod(out.fileno(), stat.st_mode & 0o640)
        os.replace(out.name, path)


if __name__ == '__main__':
    provision(Path('/etc/nwc-staging-matching'))
