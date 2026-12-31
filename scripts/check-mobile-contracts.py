"""Compare the three staging app heads with the last reviewed mobile clients."""
import argparse
import json
import os
from pathlib import Path
import re
import sys
import subprocess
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


def git_head(client):
    """Use the machine's Git credential helper without changing a checkout."""
    if not re.fullmatch(r'[\w.-]+/[\w.-]+', client['repo']):
        raise ValueError('Invalid GitHub repository')
    ref = 'refs/heads/' + client['branch']
    result = subprocess.run(
        ['git', 'ls-remote', '--exit-code', '--heads',
         'https://github.com/' + client['repo'] + '.git', ref],
        env={**os.environ, 'GIT_TERMINAL_PROMPT': '0'}, capture_output=True,
        text=True, timeout=30, check=True,
    )
    sha, actual_ref = result.stdout.strip().split()
    if actual_ref != ref:
        raise ValueError('Unexpected branch')
    return sha


def check(clients, lookup):
    status = 0
    for role in ('customer', 'agent', 'driver'):
        try:
            client = clients[role]
            head = lookup(role, client)
            if not all(re.fullmatch('[a-f0-9]{40}', value) for value in (head, client['sha'])):
                raise ValueError
        except (OSError, ValueError, TypeError, KeyError, subprocess.SubprocessError) as error:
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
    source = parser.add_mutually_exclusive_group()
    source.add_argument('--heads', type=Path, help='Fresh GitHub connector results keyed by role')
    source.add_argument('--git', action='store_true', help='Check remote branches via Git credentials')
    args = parser.parse_args()
    try:
        clients = json.loads(CLIENTS.read_text())
        heads = json.loads(args.heads.read_text()) if args.heads else None
    except (OSError, ValueError):
        print('UNKNOWN unreadable mobile review data')
        sys.exit(2)
    lookup = git_head if args.git else github_head
    sys.exit(check(clients, lambda role, client: heads[role] if args.heads else lookup(client)))
