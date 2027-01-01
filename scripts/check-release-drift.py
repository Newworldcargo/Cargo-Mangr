"""Read-only candidate/staging PHP source inventory; paths and counts only."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import sys

SCOPE = ("app", "config", "Modules", "database/migrations", "routes", "resources/views", "composer.lock")


def git(root, *args):
    return subprocess.check_output(["git", "-C", str(root), *args])


def included(name):
    return name == "composer.lock" or name.endswith(".php")


def compare(candidate, stage, ref="HEAD"):
    # Read the immutable Git tree, not possibly dirty files in the candidate checkout.
    revision = git(candidate, "rev-parse", "--verify", ref + "^{commit}").decode().strip()
    tracked = {}
    for entry in git(candidate, "ls-tree", "-r", "-z", revision, "--", *SCOPE).split(b"\0"):
        if not entry:
            continue
        meta, path = entry.split(b"\t", 1)
        mode, kind, digest = meta.decode().split()
        name = path.decode("utf8")
        if kind == "blob" and included(name):
            tracked[name] = (mode, digest)
    if not tracked or not stage.is_dir():
        raise ValueError("Candidate source or staging directory unavailable.")
    actual = {}
    for scope in SCOPE:
        root = stage / scope
        if root.is_symlink():
            raise ValueError("Staging scope includes a symlink; verify manually: " + scope)
        paths = [root] if root.is_file() else root.rglob("*")
        for path in paths:
            name = path.relative_to(stage).as_posix()
            if not included(name):
                continue
            # Never read through a symbolic link. A link is not the audited file.
            if path.is_symlink():
                actual[name] = None
            elif path.is_file():
                if any(parent.is_symlink() for parent in path.parents if parent != stage):
                    raise ValueError("Staging file includes a symlinked ancestor: " + name)
                data = path.read_bytes()
                actual[name] = hashlib.sha1(b"blob " + str(len(data)).encode() + b"\x00" + data).hexdigest()
    return {
        "candidate": revision,
        "tracked": len(tracked),
        "missing": sorted(tracked.keys() - actual.keys()),
        "changed": sorted(name for name in tracked.keys() & actual.keys()
                          if tracked[name][0] not in ("100644", "100755") or tracked[name][1] != actual[name]),
        "stage_only": sorted(actual.keys() - tracked.keys()),
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True, type=Path)
    parser.add_argument("--stage", required=True, type=Path)
    parser.add_argument("--ref", default="HEAD")
    args = parser.parse_args()
    try:
        report = compare(args.candidate.resolve(), args.stage.resolve(), args.ref)
        print(json.dumps(report, indent=2))
        sys.exit(1 if any(report[k] for k in ("missing", "changed", "stage_only")) else 0)
    except (OSError, ValueError, subprocess.SubprocessError) as error:
        print("UNKNOWN:", type(error).__name__, file=sys.stderr)
        sys.exit(2)
