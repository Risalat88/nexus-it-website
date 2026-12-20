# Nexis — Test Register

## Run 2026-12-20 (security pass)

| Suite | Result | New tests |
|---|---|---|
| Backend `php artisan test` | ✅ 73 passed, 604 assertions | `SecurityHardeningTest` (9), `DccTest::test_run_migrations_needs_a_recent_verified_backup` |
| Restaurant PC `npm test` | ✅ 11 passed | server URL check, IPC page guard |
| DCC `npm test` | ✅ 5 passed, 2.1 s (was 4/5, 236 s) | flaky test fixed |
| Flutter core | ✅ 16 passed | sign-out revokes the token, offline sign-out still completes |
| Flutter customer / rider / manager | ✅ 4 / 5 / 3 passed | — |
| `flutter analyze app packages/core` | ✅ no issues | — |
| Live test server (127.0.0.1:8123) | ✅ headers present, staff login 200, `desk/journal` with phone token 404, logout 204 then 401, Sign out rendered | — |
| Storefront `safeNext` | ✅ node check: `//evil.com`, `/\evil.com`, `https://evil.com`, `javascript:` all go to `/` | not a committed test (no JS runner in backend) |

Total: 117 automated tests, all passing.


## Run 2026-12-20 (architecture audit, no code changed)

| Suite | Command | Result | Notes |
|---|---|---|---|
| Backend (Laravel) | `cd backend; php artisan test` | ✅ 63 passed, 523 assertions, 15.8 s | SQLite `:memory:` (phpunit.xml) |
| Restaurant PC (Electron) | `cd client-pc; npm test` | ✅ 9 passed | Runs under Electron's Node |
| DCC (Electron) | `cd dcc; npm test` | ❌ 4 passed, 1 failed, 236 s | `a hanging hosting times out without holding up a healthy one` fails under load; passes alone (`node --test --test-name-pattern=hanging test/dcc.test.cjs`, 0.41 s). It leaves servers open on failure, so the run hangs (REL-05) |
| Flutter core | `cd mobile/packages/core; flutter test` | ✅ 15 passed | |
| Flutter customer | `cd mobile/apps/customer; flutter test` | ✅ 4 passed | |
| Flutter rider | `cd mobile/apps/rider; flutter test` | ✅ 5 passed | |
| Flutter manager | `cd mobile/apps/manager; flutter test` | ✅ 3 passed | |

Total: 103 tests, 102 passed, 1 flaky failure.

## Coverage gaps

| Area | Gap |
|---|---|
| Ledger on MariaDB | Triggers, CHECK constraints and `lockForUpdate` chain ordering are never run; all tests use SQLite |
| Subscriptions | No test pays for a plan; nothing asserts the unearned liability stays ≥ 0 |
| Voids | No test checks that COGS, commission and stock are reversed with the sale |
| Cancel after payment | No test for a TrxID order rejected after the customer paid |
| Period locks | Posting into a locked period is tested by inserting a lock directly; there is no lock-creation path to test |
| Authorization | No test that a mobile_only Manager token is refused on `desk/*` |
| Kitchen Flutter app | No screens, no tests |
| End-to-end | Real phones on the Cloudflare tunnel: OTP → COD order → manager list passed by API on 2026-12-19; not tried in the apps on a device |

## Earlier runs

| Date | Result |
|---|---|
| 2026-12-19 | Backend 63 passed (523 assertions); Flutter core 15 passed; tunnel smoke test (home, manifest, menu, OTP, COD order, manager queue) passed |
