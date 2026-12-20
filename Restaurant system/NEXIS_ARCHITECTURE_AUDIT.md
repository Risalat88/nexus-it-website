# Nexis — Architecture Audit

Audit date: 2026-12-20 · Branch: `backend-mfs-mode` (6 commits ahead of `origin/main`, not pushed) · 38 uncommitted paths.
Scope: the code as it is on this PC's test server. Hosting, VPS, DNS and production deployment are out of scope.
No application code was changed during this audit.

## 1. Repository layout

The git root is `D:\Nexis IT`. It holds the Nexis company website (`index.html`), the shared `CLAUDE.md`, and `Restaurant system/`:

| Folder | What it is | Stack |
|---|---|---|
| `backend/` | API, customer storefront (Blade PWA), scheduler, ledger | Laravel 12, PHP 8.3, Sanctum, minishlink/web-push |
| `client-pc/` | Restaurant PC: Manager, Kitchen and Counter POS on one desktop (hybrid setups only) | Electron 45, React 18, Vite, Tailwind 4, better-sqlite3 |
| `dcc/` | Developer Diagnostics PC (developer machines only) | Electron 45, React 18, better-sqlite3 |
| `mobile/` | Flutter workspace: `app/` (flavor shell), `packages/core`, `apps/customer`, `apps/rider`, `apps/manager` | Flutter 3.47, Dart 3.9 |
| `Nexis system diagrams.html` | UML/process diagrams (untracked) | static HTML |

## 2. Applications and their dependencies

```
Customer PWA (Blade, /)  ─┐
Customer app (Flutter)  ──┤
Rider app (Flutter)     ──┤  HTTPS JSON  /api/v1/*   (Sanctum bearer tokens)
Manager app (Flutter)   ──┼──────────────────────────►  Laravel 12 backend ──► DB (MariaDB 11.4 target; SQLite on this test server)
Kitchen app (Flutter)   ──┤                                │   ├─ jobs table (queue), cache table, sessions table
Restaurant PC (Electron)──┘  /api/v1/desk/*                │   └─ storage/ (prep sheets, encrypted backups)
DCC (Electron)  ─────────── HMAC  /api/dcc/v1/*  ─────────►┘
SMS-reader (3rd party) ──── HMAC  /api/v1/payments/sms-reader/webhook
Cron: `schedule:run` every minute → heartbeat, queue drain, quota-lock release, 05:30 morning prep, 02:30 GPS prune, 03:15 backup
```

| App | Auth | Endpoints used | Local storage |
|---|---|---|---|
| Customer PWA | Phone OTP → Sanctum token (`storefront`) | manifest, menu/availability, delivery-zones, orders, checkout/mfs, payments/{id}/trxid, tracking, subscriptions, push/subscribe | browser localStorage |
| Customer app | Phone OTP | manifest, menu, orders, checkout/mfs, subscriptions, me | SQLite (`LocalStore`) + secure storage for token |
| Rider app | Phone OTP (role `rider`) | rider/me, online, gigs, claim, location, deliver, rewards/redeem | secure storage |
| Manager app | Staff password (`auth/staff/login`, **mobile_only only**) | manager/orders, accept, cancel, approve-trxid | secure storage |
| Kitchen app | Staff password | **none**: the flavor shows only a status screen | SQLite outbox |
| Restaurant PC | Staff password (`desk/login`, **hybrid only**) | desk/sync, records patch, dine-in, settle, journal, reverse, reports/pnl, kitchen/*, manager/* | SQLite: records (3-way merge), outbox, print_jobs, tabs, conflicts; token in OS safeStorage |
| DCC | Per-client HMAC key (`dcc:rotate-key`) | dcc/v1/health, dcc/v1/repair/{action} | SQLite profiles; secret encrypted with OS safeStorage |

Database: 39 tables (users, menu/brands/combos, pantry/BOM/quotas/alarms, delivery zones, riders/GPS, orders/items, meal subscriptions/calendar, MFS SIMs/payments, accounts/journal/period locks, DCC keys/audit, system_status, backup_runs, push_subscriptions, Laravel infra tables). 18 migrations.

## 3. Feature status

Legend: ✅ implemented and tested · 🟡 partial · ❌ missing · 🔴 broken

### Ordering and kitchen
| Feature | Status | Notes |
|---|---|---|
| Menu, virtual brands, combos, quota badges | ✅ | `MenuAvailabilityController`, StorefrontTest |
| Delivery / pickup / dine-in orders, state machine | ✅ | `OrderService::FLOW`, OrderLifecycleTest |
| Daily quotas, soft locks, BOM deduction, stock alarms | ✅ | `InventoryQuotaService`, InventoryQuotaTest |
| Kitchen status, rider handover PIN, prep sheet | ✅ backend · ❌ Flutter Kitchen app | Kitchen flavor has no order screens; there is no `GET kitchen/orders` for a phone app |
| Restaurant PC POS, KOT printing, offline outbox | ✅ | client-pc tests (9) |
| Customer storefront PWA | ✅ | 6 Blade pages, redesigned (uncommitted) |

### Payments
| Feature | Status | Notes |
|---|---|---|
| `MFS_MODE` switch, official_api routes 404 | ✅ | MfsModeTest |
| TrxID: SIM rotation, submit, SMS-reader HMAC webhook, manager approval | ✅ | MfsTrxIdTest; approval needs the `trxid:approve` token ability |
| COD accept/reject (Manager app) | ✅ | |
| Official bKash/Nagad API | ❌ (by design) | `OfficialApiGateway` returns 501 |
| Refunds | ❌ | A void sets `payments.status = refunded` with no refund record or journal; a TrxID payment rejected after the customer paid leaves no refund obligation |
| Meal-plan payment | 🔴 | Subscriptions are created `pending` and never paid or activated; `postSubscriptionUpfront` has no caller |

### Accounting (verified against the code, not against earlier claims)
| Feature | Status | Notes |
|---|---|---|
| Double-entry posting, balance check, paisa maths | ✅ | `RestaurantLedgerService`, unit tests |
| Hash chain + `verifyChain()` | ✅ | Run by P&L, DCC health (cached 5 min) and `hosting:check` |
| Immutability: MariaDB triggers + CHECK constraints | 🟡 | Created only on MariaDB/MySQL; **this test server and the test suite use SQLite**, so only the Eloquent guards apply |
| Voids by reversal + different-manager PIN | 🟡 | Reverses only the `order_paid` entry; the COGS, rider-commission and stock effects stay |
| Period locks | 🟡 | Table, trigger and posting check exist; **nothing creates a lock** (no endpoint or command) |
| Postings wired: restock, wastage, order paid, COGS, rider commission, rider meal redemption, subscription meal recognition | ✅ | |
| Subscription upfront posting | 🔴 | Not called. Meal recognition debits an unearned liability that was never credited |
| Settlements: COD deposit, rider payout, supplier payment, VAT remittance, SIM→bank transfer | ❌ | Their accounts only ever grow |
| Bank, equity, opening-balance accounts | ❌ | Chart of accounts has 15 fixed codes plus one per SIM |
| Reconciliation (Prompt 06) | ❌ | No code, table, endpoint or document found in the repo, any branch, the stash, or earlier sessions |
| Financial statements (Prompt 07) | ❌ except P&L | `desk/reports/pnl` (owner, Restaurant PC). No trial balance, balance sheet or cash summary |

### Platform
| Feature | Status | Notes |
|---|---|---|
| Cron-driven scheduler, DB queue | ✅ | ScheduledCommandsTest |
| Encrypted, verified backups | ✅ | BackupCipherTest |
| Push: Web Push for the PWA | ✅ | |
| Push: FCM for Flutter apps | ❌ | `SendCustomerPush` says FCM is not wired; apps poll every 5–10 s |
| SMS (OTP, owner alerts) | 🟡 | `SendSms` only writes to `laravel.log` |
| Cloudflare proxy trust | ✅ (uncommitted) | CloudflareProxyTest |

## 4. DCC: does it exist and what can it access?

Yes: `dcc/` (Electron) and the backend routes `api/dcc/v1/*`.

- **Auth:** per-client HMAC-SHA256 key with ±5 min timestamp and single-use nonce. Bearer tokens and session cookies are refused. Every attempt is written to the hash-chained `dcc_audit_logs`. Secrets are encrypted with `APP_KEY` on the server and with OS safeStorage on the DCC.
- **Read (`health`):** setup type, MFS mode, cron lag, backup age, queue and failed jobs, TrxID queue size, **SIM usage against cap (numbers masked)**, GPS staleness, stock alarms, stuck orders, quota locks, ledger `chain_ok` and entry count, DCC audit chain, printers, pending migrations, app versions, Restaurant PC sync state.
- **Write (`repair`):** a fixed whitelist: `retry_failed_jobs`, `release_expired_locks`, `redispatch_order`, `reset_frozen_timer`, `run_hosting_check`, `clear_cache`, `run_migrations`.
- **Financial edits:** none. There is no route that posts, edits or voids journal entries, payments, SIM balances or TrxIDs. This meets the CLAUDE.md rule.
- **Concern:** `run_migrations` lets a remote key change the schema, including ledger tables, with no backup check or second approval (SEC-04).

## 5. Single-restaurant assumptions and module dependencies

Recorded only. No multi-installation work is proposed here.

- No `restaurant_id`/tenant column on any table: one database = one restaurant.
- The chart of accounts is seeded inside a migration (`2026_12_18_000006`), so account codes are fixed per install.
- VAT rate, plan discounts, subscription cutoff, reward points and minimum app version are global `.env`/config values.
- `APP_NAME` is used as the brand in SMS text and the PWA manifest. `routes/web.php` hard-codes the manifest `theme_color` `#15803d` (the old green, which conflicts with the new ember theme).
- Flutter apps compile one server address in (`--dart-define=API_BASE_URL`). The Restaurant PC stores one `api_base`.
- The DCC already supports many client profiles.
- `config/system.php` lists an `isp` vertical; there is no ISP code in this backend.

Module dependency order (each needs the ones before it):
`users/auth` → `menu/brands` → `pantry/BOM/quotas` → `orders` → `payments (MFS mode)` → `ledger` → `rider/GPS` → `subscriptions` → `reports`. DCC and the Restaurant PC depend on all of them but write only through their own whitelisted routes.

## 6. Duplicate, obsolete or conflicting implementations

| Item | Kind |
|---|---|
| Hybrid disables `auth/staff/login` (404), so the Manager phone app cannot sign in when a Restaurant PC exists. This conflicts with "Restaurant PC is an optional Manager App client". | Conflicting design |
| CLAUDE.md says MariaDB 11.4; this test server runs SQLite (`DB_CONNECTION=sqlite`) | Conflict between docs and setup |
| CLAUDE.md says "FCM push"; FCM is not implemented | Conflict between docs and code |
| `desk/*` routes (journal, reverse, records, P&L) check role but not setup type or token ability, so a Manager-app token can call them in mobile_only | Mode leak |
| `resources/views/welcome.blade.php`, `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php` | Laravel boilerplate |
| `isp` vertical in config | Dead config |
| PWA manifest green `#15803d` vs the redesigned theme | Obsolete value |
| The Nexis company website and the restaurant system share one git repo | Repository mixing |
| `mobile/*/build/` test caches on disk | Build output (check .gitignore) |
