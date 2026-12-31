"""Read-only comparison of a committed release and an unpacked Laravel tree."""
import argparse
import hashlib
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[1]
TREES = ('app', 'config', 'Modules', 'database/migrations', 'routes', 'resources/views')
FILES = ('composer.lock', 'public/js/consignment-import-customers.js')


def compare(target, revision):
    def git(*args):
        return subprocess.check_output(['git', *args], cwd=ROOT)

    commit = git('rev-parse', '--verify', '--end-of-options', revision + '^{commit}').decode().strip()
    expected = {}
    for entry in git('ls-tree', '-rz', commit, '--', *TREES, *FILES).split(b'\0'):
        if not entry:
            continue
        meta, name = entry.decode().split('\t', 1)
        if name.endswith('.php') or name in FILES:
            expected[name] = meta.split()[2]
    if not expected or not (target / 'artisan').is_file():
        raise ValueError('Missing source or Laravel tree')
    actual = {f.relative_to(target).as_posix() for root in TREES
              for f in (target / root).rglob('*.php') if f.is_file() or f.is_symlink()}
    actual.update(name for name in FILES if (target / name).is_file())
    differences = []
    for name in sorted(actual | expected.keys()):
        path = target / name
        if name not in expected:
            differences.append(('extra', name))
        elif name not in actual:
            differences.append(('missing', name))
        elif path.is_symlink() or not path.resolve().is_relative_to(target):
            differences.append(('linked', name))
        else:
            body = path.read_bytes()
            blob = b'blob %d\0' % len(body) + body
            if hashlib.sha1(blob).hexdigest() != expected[name]:
                differences.append(('changed', name))
    print(f'Compared {len(expected)} paths at {commit}')
    for reason, name in differences:
        print('STOP', reason, name)
    if not differences:
        print('PASS release tree matches in scope')
    return int(bool(differences))


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('target', type=Path)
    parser.add_argument('--revision', default='HEAD')
    args = parser.parse_args()
    sys.exit(compare(args.target.resolve(strict=True), args.revision))
