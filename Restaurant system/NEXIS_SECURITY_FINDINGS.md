# Nexis — Security, Payment, Accounting and Reliability Findings

Audit date: 2026-12-20. Severity: **Critical** (money or ledger can be wrong now) · **High** · **Medium** · **Low**.
Hosting and production deployment are out of scope; findings are about the code and the PC test server.

## Accounting

| ID | Sev | Finding | Where |
|---|---|---|---|
| ACC-01 | Critical | Meal plans have no payment step: subscriptions stay `pending`, `postSubscriptionUpfront` is never called, yet `restaurant:morning-prep` recognizes delivered meals (Dr unearned liability / Cr revenue). The liability goes negative and revenue is recorded with no cash behind it. | `SubscriptionService::create`, `MorningPrep`, `RestaurantLedgerService::recognizeSubscriptionMeal` |
| ACC-02 | High | A void reverses only the `order_paid` entry. The order's `bom_cogs`/`rider_commission` entries and the stock deduction stay. The payment is marked `refunded` with no refund record, payout journal or SIM usage adjustment. | `DeskController::reverse` |
| ACC-03 | High | Money a customer sent to a personal SIM is not recorded if the manager then rejects the order (`cancel` sets the payment to `rejected`). There is no "refund owed" record, so the SIM balance will not reconcile. | `OrderService::cancel` |
| ACC-04 | High | Period locks can't be used: nothing inserts into `accounting_period_locks` (no endpoint, command or UI). | ledger migration, `assertPeriodOpen` |
| ACC-05 | High | Settlement postings are missing: `cod_clearing`, `rider_earnings_payable`, `supplier_payable`, `vat_payable` and the SIM accounts only ever grow. There is no bank, equity or opening-balance account. | chart of accounts in ledger migration |
| ACC-06 | Medium | The hash covers the header but not `memo`, `void_pin_verified_at`, `void_approved_at` or line `memo`. Those fields can be changed without the chain check noticing (only where triggers are absent). | `RestaurantLedgerService::HASHED` |
| ACC-07 | High | On SQLite (this test server and the whole test suite) there are no append-only triggers or CHECK constraints. Query-builder `update()`/`delete()` bypass the Eloquent guards. The MariaDB trigger path has never been tested. | ledger migration, `phpunit.xml` |
| ACC-08 | Medium | `verifyChain()` re-hashes the whole ledger on every P&L request. It will slow down as the ledger grows. | `DeskController::pnl` |
| ACC-09 | Medium | No reconciliation or financial statements exist (no trial balance or balance sheet), contrary to the reported Prompt 06/07 progress. | — |

## Payments

| ID | Sev | Finding | Where |
|---|---|---|---|
| PAY-01 | Medium | Manual TrxID approval trusts the amount the manager types; nothing proves the SIM actually received it (by design without the SMS-reader). There is no second-person check for large amounts. | `TrxIdGateway::approve` |
| PAY-02 | Low | Two checkouts from the same phone at the same moment can both pass the one-pending-payment rule (documented shortcut). | `TrxIdGateway::checkout` |
| PAY-03 | Low | An SMS that arrives before the customer submits the TrxID is dropped (documented shortcut); it needs manual approval. | `TrxIdGateway::handleWebhook` |
| PAY-04 | Info | `official_api` correctly returns 404 by route middleware and 501 in the gateway. | `RequireMfsMode`, `OfficialApiGateway` |

## Authorization and security

| ID | Sev | Finding | Where |
|---|---|---|---|
| SEC-01 | High | `desk/*` routes check role only. A Manager-app token (mobile_only) can call `desk/journal`, `desk/journal/{id}/reverse`, `desk/records/*` and (as owner) `desk/reports/pnl`; only `sync` and `login` check `setup_type`. The tokens' `desk` ability is never checked. | `routes/api.php`, `DeskController` |
| SEC-02 | High | Customer OTP codes are written in plain text to `storage/logs/laravel.log` because the SMS gateway is not wired. Anyone with log access can sign in as any customer or rider. | `SendSms` |
| SEC-03 | Medium | The void PIN is 4–8 characters, checked against every manager's hash; the only throttle is the route (5/min per user). | `reverseJournalWithApproval` |
| SEC-04 | Medium | The DCC `run_migrations` repair changes the live schema (including ledger tables) from a remote key, with no backup-age check or second approval. | `DccController::repair` |
| SEC-05 | Medium | `DemoSeeder` creates staff with a shared known password (`nexis-test-2026`) and riders with a COD deposit. It must never run outside the test PC. | `database/seeders/DemoSeeder.php` |
| SEC-06 | Low | Restaurant PC SQLite (orders, payments, TrxIDs) is unencrypted on disk; the token is protected by safeStorage. | `client-pc/electron/store.cjs` |
| SEC-07 | Low | The SMS-reader webhook is public but HMAC-signed with a ±300 s window, and returns 404 when no secret is set. There is no nonce, so a replay inside the window is possible; this is harmless because matching is idempotent. | `TrxIdGateway::handleWebhook` |
| SEC-08 | Info | Electron windows use contextIsolation, sandbox, no nodeIntegration, navigation guard and denied window.open. The DCC refuses plain http except for local hosts. | both `main.cjs` |
| SEC-09 | Info | Cloudflare `trustProxies` is limited to Cloudflare ranges and localhost; tested. | `bootstrap/app.php` (uncommitted) |

## Offline sync, reliability and data loss

| ID | Sev | Finding | Where |
|---|---|---|---|
| REL-01 | High | 38 paths of work are uncommitted (redesign, Cloudflare trust, DemoSeeder, fonts), and the branch is 6 commits ahead of `origin/main` and not pushed. One disk failure loses them. Drive D: already disconnected once in the previous session. | git |
| REL-02 | Medium | Restaurant PC: a dine-in upload that fails permanently can be discarded (`discardFailed`) after its KOT has printed. Food is cooked, but the server has no order or revenue. | `client-pc/electron/sync.cjs` |
| REL-03 | Medium | The Flutter apps rely on 5–10 s polling only (no FCM), which drains battery. The Kitchen phone app has no order screens. | `mobile/` |
| REL-04 | Medium | Hybrid setups turn off the Manager phone app (staff login is 404), so a Restaurant PC outage leaves no way to approve TrxIDs. | `AuthController::staffLogin` |
| REL-05 | Low | The DCC test "hanging hosting times out" is timing-sensitive. Under load it fails, and its servers are not closed after the failure, so the suite hangs about 4 minutes. | `dcc/test/dcc.test.cjs` |
| REL-06 | Low | Test server runs on SQLite with the cache, queue and sessions all in the DB. Behaviour under MariaDB (locking, triggers) is untested. | `backend/.env` |

## Remediation pass — 2026-12-20

Every finding above was re-checked against the code before changing anything. New issues found during the pass are numbered SEC-10 onward.

### Fixed

| ID | Fix | Regression test |
|---|---|---|
| SEC-01 | `desk/*` now needs `setup_type=hybrid` (404 otherwise) **and** a personal access token with the `desk` ability (403 otherwise), via `RequireDeskToken` | `SecurityHardeningTest::test_phone_app_tokens_cannot_use_restaurant_pc_routes` |
| SEC-02 | `SendSms` logs the phone masked and digit runs of 4+ as `[redacted]` unless `APP_ENV=local` (the test PC keeps plain codes so real-device testing still works) | `test_sign_in_codes_are_redacted_from_logs_off_the_test_pc` |
| SEC-03 | 5 refused voids per requester lock voids for 15 minutes (on top of the 5/min route throttle) | `test_void_pin_guessing_locks_voids` |
| SEC-04 | DCC `run_migrations` refuses unless a verified backup is under 26 h old | `DccTest::test_run_migrations_needs_a_recent_verified_backup` |
| SEC-05 | `DemoSeeder` throws unless `APP_ENV` is local or testing | `test_demo_seeder_refuses_outside_test_machines` |
| SEC-10 (new) | Open redirect on website sign-in: `?next=/\evil.com` passed the old check. Replaced with a same-origin URL check | Node check of `safeNext` (no JS test runner in backend) |
| SEC-11 (new) | No way to revoke a token. Added `POST /api/v1/auth/logout`; website, Restaurant PC and Flutter sign-out call it (best effort, local sign-out always completes) | `test_logout_revokes_the_token_at_once`; Flutter `sign out revokes the token on the server…` |
| SEC-12 (new) | OTP tokens had `*` abilities. Customer/rider tokens now carry only their role | `test_tokens_carry_narrow_abilities_and_staff_tokens_expire` |
| SEC-13 (new) | Staff and Restaurant PC tokens never expired. They now expire after 30 days | same test |
| SEC-14 (new) | Staff password guessing spread over many IPs was unlimited. Added 20 failures/hour per account | `test_staff_account_locks_after_failures_from_many_addresses` |
| SEC-15 (new) | Rider delivery OTP (4 digits) had no throttle. Now 10/min; TrxID approval 30/min | `test_rider_delivery_code_cannot_be_guessed_quickly` |
| SEC-16 (new) | No browser security headers. Added `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy` on every response | `test_security_headers_on_pages_and_api` |
| SEC-17 (new) | Restaurant PC would send the staff password and token over plain http to any host. Now http only for localhost, LAN ranges and `*.test` | client-pc `staff sign-in never goes over plain http outside this shop` |
| SEC-18 (new) | Restaurant PC and DCC trusted IPC from any `file://` page and any origin starting with the dev URL. Now only the exact bundled `index.html` or the exact dev origin | client-pc `IPC answers only the bundled page…` |
| SEC-19 (new) | Android `allowBackup` defaulted to true, copying the app database into device backups. Now off | manual (manifest) |
| REL-05 | DCC timeout test now closes its servers in `finally` and allows 390 ms | DCC suite 5/5 in about 2 s |

### Verified, no change needed
- IDOR: order tracking, subscription calendar/day edits, TrxID submit and MFS checkout check the customer; rider show/location/deliver check the assigned rider; manager/kitchen/desk routes are role-gated server-side.
- Mass assignment: no `$request->all()`/`fill()`; writes use validated arrays with `forceCreate`/`forceFill`; `User::$fillable` excludes `role`.
- SQL injection: the only interpolated `DB::raw` values are `(int)` casts; the `desk/records/{table}` name is whitelisted.
- XSS: Blade has no `{!! !!}`, the storefront renders through Alpine `x-text`, React escapes, Flutter has no HTML.
- File uploads/downloads: none exist. Backups and prep sheets stay in `storage/`, outside `public/`.
- Secrets: `.env`, SQLite DB and keystores are untracked; Flutter binaries contain only `API_BASE_URL`; DCC and Restaurant PC secrets use OS safeStorage; Flutter tokens use the Keystore/Keychain.
- Electron: contextIsolation, sandbox, no nodeIntegration, CSP, permission requests denied, webviews blocked.
- Debug: `APP_DEBUG=false` on the test PC; exceptions return generic messages; DCC health is HMAC-only.

### Still open (explicit)

| ID | Risk | Why not fixed now |
|---|---|---|
| SEC-06 | Restaurant PC SQLite (orders, TrxIDs) and the Flutter customer's saved addresses are not encrypted at rest | Needs SQLCipher builds; relies on the OS account today |
| SEC-07 | SMS-reader webhook has no nonce (300 s replay window) | Matching is idempotent; low impact |
| SEC-20 | Website token is in `localStorage` and there is no Content-Security-Policy | Alpine needs `unsafe-eval` and Leaflet loads map tiles; a CSP needs the Alpine CSP build and testing on phones |
| SEC-21 | Customer and rider tokens never expire | Expiry would sign people out of their own phones; needs a refresh flow |
| SEC-22 | Tokens issued before this pass keep `*` abilities and no expiry until they sign out | Revoking them would sign out the test devices; revoke all staff tokens before any real use |
| SEC-23 | The per-account lockout lets someone lock a manager out for an hour by guessing | Trade-off accepted versus unlimited guessing; managers can still use another account |
| SEC-24 | The APKs on the test phones predate this pass: they don't call logout and still allow backup | Rebuild the APKs to pick it up |
| PAY-01 · PAY-02 · PAY-03 | Manual TrxID amount trust, simultaneous checkout race, early SMS dropped | Payment flow changes, not this pass |
| REL-02 · REL-04 · ACC-01…09 | Discarded dine-in uploads, hybrid disables Manager app, accounting gaps | Out of scope for a security pass |
