#!/usr/bin/env python3
"""Fail-closed structural evidence gate. No deployment, network, credentials or mutations."""
import argparse
import datetime as dt
import json
import re
import sys
from pathlib import Path

ROLES = ("backend", "customer", "agent", "driver")
PROJECTS = {
    "customer": "ec25eeec-6f29-46f8-8cfd-b57f04505295",
    "agent": "837bac65-9e82-43bb-8328-eaec1684cc30",
    "driver": "811bb066-f9d0-48b8-87be-2bb57e9c5152",
}
SHA = re.compile(r"[0-9a-f]{40}")
UUID = re.compile(r"[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}", re.I)
STAGING_CHECKS = (
    "backend-locked-ci", "customer-locked-ci", "agent-locked-ci", "driver-locked-ci",
    "authenticated-role-isolation", "booking-and-payment-recovery-sandbox",
    "three-role-custody-golden-thread", "custody-count-and-revoked-grant-recovery",
    "finance-ledger-reconciliation", "legacy-warehouse-and-dispatch",
    "security-upload-and-session", "clean-install-and-upgrade", "backup-restore",
    "worker-monitoring-and-rollback",
)
PRODUCTION_CHECKS = (
    "production-auth-and-role-model", "production-payment-configuration",
    "production-customer-build", "production-agent-build", "production-driver-build",
    "credential-rotation-and-history-review", "production-canary-and-rollback",
    "product-signoff", "finance-signoff", "operations-signoff", "security-signoff",
)

def mapping(value):
    return value if isinstance(value, dict) else {}

def nonempty(value):
    return isinstance(value, str) and bool(value.strip())

def match(pattern, value):
    return isinstance(value, str) and bool(pattern.fullmatch(value))

def timestamp(value):
    if not nonempty(value):
        return False
    try:
        instant = dt.datetime.fromisoformat(value.replace("Z", "+00:00"))
        return instant.tzinfo is not None and instant <= dt.datetime.now(dt.timezone.utc) + dt.timedelta(minutes=5)
    except (ValueError, OverflowError):
        return False

def template(candidate):
    return {
        "schemaVersion": 1, "candidate": candidate, "drift": {}, "stagingAttestation": {},
        "android": {role: {"publication": {}, "device": {}} for role in PROJECTS},
        "checks": {key: {"status":"pending", "reviewer":"", "checkedAt":"", "evidence":""}
                   for key in STAGING_CHECKS + PRODUCTION_CHECKS},
    }

def evaluate(candidate, report, scope):
    """Return explicit blockers. A valid record is not proof that a human attestation is genuine."""
    errors = []
    def require(condition, label):
        if not condition:
            errors.append(label)
    candidate = mapping(candidate)
    report = mapping(report)
    require(set(candidate) == set(ROLES) and all(match(SHA, candidate.get(role)) for role in ROLES),
            "candidate: four full immutable Git SHAs required")
    require(type(report.get("schemaVersion")) is int and report.get("schemaVersion") == 1 and report.get("candidate") == candidate,
            "evidence: wrong schema or candidate")
    drift = mapping(report.get("drift"))
    require(drift.get("candidate") == candidate.get("backend") and type(drift.get("tracked")) is int
            and drift.get("tracked",0) > 0 and all(drift.get(key) == [] for key in ("missing","changed","stage_only")),
            "backend: source drift unresolved or wrong candidate")
    att = mapping(report.get("stagingAttestation"))
    require(type(att.get("schemaVersion")) is int and att.get("schemaVersion") == 1 and att.get("environment") == "staging"
            and att.get("candidate") == candidate.get("backend") and timestamp(att.get("checkedAt"))
            and all(att.get(key) == [] for key in ("pendingMigrations","missingSchema","missingRoutes")),
            "backend: missing staging schema/route/migration evidence")
    require(all(att.get(key) is False for key in ("debugEnabled","liveCollectionsEnabled","providerCollectionsEnabled")),
            "staging: debug/real collection safety not proven")
    require(all(type(att.get(key)) is bool for key in ("pieceChecksEnabled","matchingEnabled")),
            "staging: feature flag state not recorded")
    android = mapping(report.get("android"))
    for role, project in PROJECTS.items():
        entry = mapping(android.get(role))
        pub = mapping(entry.get("publication"))
        device = mapping(entry.get("device"))
        require(type(pub.get("schemaVersion")) is int and pub.get("schemaVersion") == 1 and pub.get("role") == role and pub.get("revision") == candidate.get(role)
                and pub.get("channel") == role+"-staging-qa" and pub.get("projectId") == project
                and pub.get("platform") == "android" and pub.get("publicationVerified") is True
                and pub.get("deviceVerified") is False and match(UUID,pub.get("updateId"))
                and match(SHA,pub.get("runtimeVersion")) and match(SHA,pub.get("savedRuntime"))
                and type(pub.get("savedRuntimeMatches")) is bool
                and pub.get("savedRuntimeMatches") == (pub.get("runtimeVersion") == pub.get("savedRuntime"))
                and nonempty(pub.get("runId")) and pub["runId"].isdigit() and int(pub["runId"]) > 0
                and timestamp(pub.get("checkedAt")),
                role+": current QA publication/manifest missing or invalid")
        # Compatibility of the previously saved APK is not a substitute for an actual loaded update.
        require(match(UUID,device.get("loadedUpdateId")) and match(SHA,device.get("installedRuntime"))
                and device.get("loadedUpdateId") == pub.get("updateId")
                and device.get("installedRuntime") == pub.get("runtimeVersion")
                and device.get("revision") == candidate.get(role)
                and device.get("channel") == role+"-staging-qa"
                and device.get("role") == role and timestamp(device.get("checkedAt"))
                and nonempty(device.get("reviewer")) and nonempty(device.get("evidence")),
                role+": compatible installed device and loaded update not attested")
    checks = mapping(report.get("checks"))
    for key in STAGING_CHECKS + (PRODUCTION_CHECKS if scope == "production" else ()):
        row = mapping(checks.get(key))
        require(row.get("status") == "pass" and timestamp(row.get("checkedAt"))
                and nonempty(row.get("reviewer")) and nonempty(row.get("evidence")),
                key+": missing passing reviewed evidence")
    return errors

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True, type=Path, help="JSON of exact four current refs, fetched independently")
    parser.add_argument("--evidence", type=Path, help="Private reviewed evidence JSON")
    parser.add_argument("--scope", choices=["staging","production"], default="production")
    parser.add_argument("--template", action="store_true", help="Print empty evidence template; never passes a release")
    args = parser.parse_args()
    if args.template == bool(args.evidence):
        parser.error("provide exactly one of --template or --evidence")
    try:
        candidate = json.loads(args.candidate.read_text())
        if not isinstance(candidate, dict) or set(candidate)!=set(ROLES) or not all(match(SHA, s) for s in candidate.values()):
            raise ValueError("candidate")
        if args.template:
            print(json.dumps(template(candidate), indent=2))
            return 0
        errors = evaluate(candidate, json.loads(args.evidence.read_text()), args.scope)
        print(json.dumps({"scope":args.scope,"decision":"HOLD" if errors else "EVIDENCE_COMPLETE",
                          "candidate":candidate,"blockers":errors,
                          "note":"Structural gate only; independent evidence verification and release authority still required."}, indent=2))
        return 1 if errors else 0
    except (OSError, ValueError, TypeError, OverflowError):
        print("HOLD: invalid or unavailable candidate/evidence document.", file=sys.stderr)
        return 2

if __name__ == "__main__":
    sys.exit(main())
