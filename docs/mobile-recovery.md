# Staging mobile authentication checks

Run these commands from the staging Laravel directory on the VPS with a deployment account that can reach the local HTTPS listener. The web service account has restricted outbound connections. Leave its firewall rules in place.

## Routine checks

```sh
python3 scripts/staging-auth.py
```

The runner checks staging configuration, migrations, the enrolled database login, the active Customer profile, independent Agent and Driver grants, OTP behavior in memory, SMTP configuration, and HTTP routing. It does not send an OTP or attempt to log in with the user's password. PENDING means a live session test has not run. The runner does not use a saved password file.

When more than one login is enrolled, add `--user-id` with the numeric users.id. This is the login ID, which can differ from the Customer profile ID. Use `--role customer`, `--role agent` or `--role driver` to check a single app. Endpoint protection checks still cover all apps. See [onboarding](mobile-onboarding.md) for staging enrollment.

## Live sessions

```sh
python3 scripts/staging-auth.py --sessions
```

Use a private terminal. The password prompt hides input and the runner keeps credentials in memory. All selected apps use the same enrolled login. Mobile session checks include identity, session persistence, app separation, logout and token revocation. The Customer test ages only its own new session to verify renewal. Browser and physical-device restart checks are separate.

## Password reset

Only run `--otp-reset` with an explicit request to change the selected login's password. Choose one app. The command needs the current password, explicit confirmation, a new password and the code delivered to the enrolled account email. A successful reset affects **every app sharing this login** and invalidates earlier sessions. The runner checks replay rejection, old credentials, the new login and logout. No password is saved. If the run stops after the server accepts the reset, the new password is already in effect.

## Nginx

Use `--apply` separately for reviewed Nginx changes. A new or IP-restricted installation requires `--tester-ip`. An existing managed configuration without an IP restriction can retain that configuration. Only the staging host should serve these routes. The admin dashboard and unrelated endpoints must remain protected.

Run database-refreshing tests only in an isolated checkout. Never put passwords, codes, tokens or private account details in tickets or Git.
