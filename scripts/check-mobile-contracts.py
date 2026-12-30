"""Compare the three staging app heads with the last reviewed mobile clients."""
import argparse
import json
import os
from pathlib import Path
import re
import sys
from urllib.parse import quote
from urllib.request import Request, urlopen

CLIENTS = Path(__file__).resolve().parents[1] / 'tests/mobile/clients.json'


def github_head(client):
    repo = client['repo']
    branch = quote(client['branch'], safe='')
    headers = {'Accept': 'application/vnd.github+json'}
    token = os.getenv('GH_TOKEN') or os.getenv('GITHUB_TOKEN')
    if token:
        headers['Authorization'] = f'Bearer {token}'
    request = Request(f'https://api.github.com/repos/{repo}/commits/{branch}', headers=headers)
    with urlopen(request, timeout=15) as response:
        return json.load(response)['sha']


def check(clients, lookup):
    status = 0
    for role in ('customer', 'agent', 'driver'):
        try:
            client = clients[role]
            head = lookup(role, client)
            if not all(re.fullmatch('[a-f0-9]{40}', value) for value in (head, client['sha'])):
                raise ValueError
        except (OSError, ValueError, TypeError, KeyError) as error:
            print(f'UNKNOWN {role} ({type(error).__name__})')
            status = 2
            continue
        if head == client['sha']:
            print(f'PASS {role} {head}')
        else:
            print(f"REVIEW {role} https://github.com/{client['repo']}/compare/{client['sha']}...{head}")
            status = max(status, 1)
    return status


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--heads', type=Path, help='Fresh GitHub connector results keyed by role')
    args = parser.parse_args()
    try:
        clients = json.loads(CLIENTS.read_text())
        heads = json.loads(args.heads.read_text()) if args.heads else None
    except (OSError, ValueError):
        print('UNKNOWN unreadable mobile review data')
        sys.exit(2)
    sys.exit(check(clients, lambda role, client: heads[role] if args.heads else github_head(client)))
