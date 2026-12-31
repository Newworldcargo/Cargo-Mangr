[Platform audit and release blockers](nwc-platform-audit.md)

# Phase 12 staging verification · 31 December 2026

**Release decision — hold production promotion.** The next acceptance run needs compatible Android builds, the app screens connected to the services, and an authorized local delivery on staging.

## Backend evidence

GitHub and the staging checkout comparison agree on [89192c7a](https://github.com/Newworldcargo/Cargo-Mangr/commit/89192c7aa3b9cc871489f457a2ca113fb7667ff4) on `feature/mobile-onboarding`. The [mobile review](mobile-client-review.md) pins the three staging heads. Each changed documentation only since the last Laravel fixture replay.

- `python3 scripts/phase-4-readiness.py` matched 148 scoped files and checked routes, migrations and provider configuration. No collection was initiated.
- On staging, `python3 scripts/staging-auth.py` reported 80 PASS lines, 215 registered migrations and zero pending. It verified enrollment for all three roles, simulated OTP handling, SMTP configuration, browser guards and unauthenticated API behavior. The exact Customer confirmation GET reached Laravel and returned 401 JSON without a token.
- Eighteen additional negative checks returned 401 JSON without a Basic challenge. For each role these covered conversation list, history, send and read. For Agent and Driver they also covered assignment actions, incident reporting and scan.
- Authenticated sessions remain pending. No credential for the enrolled real login was supplied for this run. No alternate test identity was substituted. The staging database had zero mobile assignments and zero confirmation events at review time. No live mail, device location, payment or custody action was exercised.

## Android QA evidence

The [mobile release notes](https://github.com/georgemunganga/new-world-cargo-mobile/blob/d2e6e9788c368142129f4a0d1e14f0e4ff3e2b00/docs/nwc/phase-12.md) identify the saved APK runtimes. GitHub job results and Expo manifests were checked separately. Each row represents a QA channel and runtime request. Actual phones may have other builds.

| App and QA channel | Runtime requested | Update ID returned by Expo | Phase 12 |
| --- | --- | --- | --- |
| [Customer](https://github.com/georgemunganga/new-world-cargo-mobile/actions/runs/52978479959) · customer-staging-qa | `c01cf5f2e291554f17a11ee890dcbf1e5fa40382` | `01a2cb01-04a6-7fec-abc0-a0894605a725` | Release job failed before steps ran |
| [Agent](https://github.com/Greenwebb/ncw-agents/actions/runs/52978499500) · agent-staging-qa | `5079c85b36e96583ae8944fe1603a86a2845e1f6` | `01a2c62c-6c75-7f5d-9a0d-a1c56fbd183a` | Saved APK receives a different update |
| Agent · agent-staging-qa | `7e7f855a6d0b2f891e915d69edb56e04ac755782` | `01a2cc6d-0413-766d-9f50-47642f80cd6d` | Matches publication |
| [Driver](https://github.com/Greenwebb/nwc-driver/actions/runs/52978490459) · driver-staging-qa | `417c625762e75080884ed9116b8fb3f5200b5866` | `01a2c62c-59f4-7364-8e89-bd0de0c48341` | Saved APK receives a different update |
| Driver · driver-staging-qa | `3e761f61e06ab5baff582b133cf66ca2c4933c57` | `01a2cc6d-0b11-7a4a-b81d-1d6aa0afad19` | Matches publication |

## Acceptance sequence

1. **Release owner** — Resolve the reported Customer GitHub billing lock and rerun the original QA workflow. Verify the QA package, project, signing identity, channel and native fingerprint before publishing. The saved Customer APK uses `com.nwcargo.app.preview.qa` while the source configuration targets `com.nwcargo.app`. Keep production identifiers unchanged.
2. **Mobile team** — Confirm screen integration. Inspect the installed package, channel, runtime and update ID on each device. Install compatible QA binaries where needed. Never force runtime compatibility. Relaunch and verify the actual loaded update ID.
3. **QA and backend** — Run `python3 scripts/staging-auth.py --sessions` privately from the staging Laravel root for the enrolled account. Verify separate role sessions, wrong-role rejection, restart persistence and logout. Confirm inbox OTP delivery separately. Keep passwords, tokens and codes out of reports.
4. **Operations and QA** — Prepare an authorized [local delivery](mobile-phase-4.md) with separate eligible Customer, Agent and Driver identities. Staging collections are live. Obtain approval for a real charge before initiating one. Never edit payment flags. Rehearse interrupted writes, exact owner receipt lookup, recovery after relaunch, [incident returns](mobile-phase-5.md) and [conversation access](mobile-conversations.md). Check for exactly one custody event per action and no duplicate ledger postings.
5. Record the tested build and update IDs, time, redacted results and remaining failures. Keep release approval pending until device and backend evidence cover the same versions.
