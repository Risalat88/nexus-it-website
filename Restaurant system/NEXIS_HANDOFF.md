# Nexis — Handoff

Updated: 2026-12-20, after the architecture audit. Read with `NEXIS_PROGRESS.md` (plan) and `NEXIS_SECURITY_FINDINGS.md` (risk IDs).

## Where things stand
- Branch `backend-mfs-mode`, 6 commits ahead of `origin/main`, not pushed; 38 uncommitted paths (see the changelog's Unreleased section).
- Tests: 102 of 103 pass; the one failure is the flaky DCC timeout test (REL-05).
- No accounting progress documents existed before this audit. Reconciliation and financial statements are **not** built; see the progress file for the corrected order.

## PC test server (do not change)
- Laravel: `php artisan serve --port=8123` (launch.json entry `storefront`), SQLite `backend/database/database.sqlite`, `APP_DEBUG=false`.
- Queue worker: `php artisan queue:work database --sleep=2` (background).
- Public URL: Cloudflare quick tunnel `https://bear-recycling-maintaining-echo.trycloudflare.com`. It changes on restart, and the APKs then need rebuilding.
- Test accounts (DemoSeeder): manager `manager@nexis.test`, kitchen `kitchen@nexis.test` (password in `DemoSeeder.php`), rider `01700000003`, customer `01700000001`. OTP codes appear in `backend/storage/logs/laravel.log`.

## Hard rules to keep (CLAUDE.md)
- `MFS_MODE` is trxid or official_api; official_api stays 404 until enabled.
- TrxID approval only in the Manager app or Restaurant PC (`trxid:approve` token ability).
- Ledger is append-only; voids only by reversal with a different manager's PIN; period locks.
- DCC has zero financial-edit access.
- Restaurant PC is a client of the server, never a server.

## Next prompt
Prompt 1 in the progress plan (commit and push), then Prompt 2 (SEC-01/SEC-02), then Prompt 3 (meal-plan payment, ACC-01).
