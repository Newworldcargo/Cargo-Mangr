# Mobile staging API

Use feature/mobile-staging-api in all three repositories. Backend base is Cargo-Mangr main at 8c4c9bd. Preserve any VPS-only routes and changes before switching code. Inspect git status and the diff first. Do not overwrite local changes. No CI changes, migrations or seed jobs are required by this patch.

In the isolated staging environment use APP_ENV=staging and the existing INSTALLATION=true. Use an isolated persistent cache (file or staging Redis). Set NWC_STAGING_AGENT_USER_IDS and NWC_STAGING_DRIVER_USER_IDS to comma-separated users.id values of verified synthetic accounts only. Never add copied real accounts. Agent approval is explicit for this preview. Drivers also require role 5 and a matching drivers.user_id. Refresh stale route and config caches on staging. Run php scripts/mobile-staging-check.php to list missing schema or pending registered migrations. Review pending changes separately before applying anything. Do not run RefreshDatabase tests against staging. Use an isolated disposable SQLite testing environment for php artisan test --filter=MobileStagingTest.

Both apps use https://staging.newworldcargo.com/api/v1/mobile/{role}/auth for agent and driver. POST login accepts JSON email and password. GET me uses the returned data.access_token as a Bearer token. POST logout revokes it. Cache-backed sessions last eight hours and cannot authorize the portal or the existing Driver login. Staging checks should return 422 on empty login and 401 on anonymous me for each role. Confirm login, relaunch, sign out and rejection of the old token with synthetic accounts only. Never share tokens or passwords.

This is an authentication preview. Dispatch, order transfer and delivery remain separate demo workflows.
