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
