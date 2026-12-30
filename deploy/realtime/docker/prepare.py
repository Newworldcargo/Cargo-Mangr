"""Generate private files outside Git. Run as root for the container UID mappings."""
import argparse
import json
import os
import secrets
from pathlib import Path

parser = argparse.ArgumentParser()
parser.add_argument("directory", type=Path)
parser.add_argument("--origin", required=True, help="HTTPS origin for this environment")
parser.add_argument("--existing", type=Path, help="Reuse same-environment gateway keys at cutover")
args = parser.parse_args()
if os.geteuid() != 0 or not args.origin.startswith("https://"):
    parser.error("Use root and an HTTPS origin")
path = args.directory.resolve()
if Path(__file__).resolve().parents[3] in path.parents:
    parser.error("Store secrets outside this checkout")
os.umask(0o077)
path.mkdir(mode=0o700, exist_ok=False)
c = json.loads((Path(__file__).parent.parent / "centrifugo.json").read_text())
if args.existing:
    prev = json.loads(args.existing.read_text())
    if prev["client"]["allowed_origins"] != [args.origin]:
        parser.error("Cross-environment key reuse is not allowed")
    signing, api = prev["client"]["token"]["hmac_secret_key"], prev["http_api"]["key"]
else:
    signing, api = secrets.token_hex(32), secrets.token_hex(32)
if min(len(signing),len(api)) < 32 or signing == api:
    parser.error("Invalid existing keys")
redis = secrets.token_hex(32)
c["client"]["token"].update(hmac_secret_key=signing, issuer=args.origin)
c["client"].update(allowed_origins=[args.origin], connection_limit=2000)
c["http_api"]["key"] = api
if args.existing:
    c["client"]["token"]["issuer"] = prev["client"]["token"]["issuer"]
c["http_server"].update(address="0.0.0.0", internal_address="0.0.0.0")
c["engine"] = {"type":"redis","redis":{"address":["redis://redis:6379"],"password":redis}}
c["health"] = {"enabled":True}
c["prometheus"] = {"enabled":True}
for name, uid, content in [
    ("gateway.json", 1000, json.dumps(c)),
    ("redis.conf", 999, f'bind 0.0.0.0\nrequirepass {redis}\nsave ""\nappendonly no\nmaxmemory 64mb\nmaxmemory-policy noeviction\n'),
]:
    dest = path / name
    dest.write_text(content)
    os.chown(dest, uid, 1000)
    dest.chmod(0o400)
