# Nexis — Handoff

Updated: 2026-12-20, after the security pass. Read with `NEXIS_PROGRESS.md` (plan) and `NEXIS_SECURITY_FINDINGS.md` (risk IDs).

## Where things stand
- Branch `backend-mfs-mode` is pushed; PR Risalat88/nexus-it-website#1 into `main` is open. The security pass is not committed yet.
- Tests: 117 of 117 pass.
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

## Security pass (2026-12-20)
- Fixed and tested: see "Remediation pass" in `NEXIS_SECURITY_FINDINGS.md`. 117 automated tests pass.
- Behaviour changes to know: phone-app tokens get 404/403 on `desk/*`; staff tokens expire after 30 days; 20 wrong passwords in an hour pause a staff account; 5 refused voids pause voids for 15 minutes; DCC `run_migrations` needs a backup under 26 h.
- The test PC (`APP_ENV=local`) still logs OTP codes in clear so phones can sign in; any other environment redacts them.
- Rebuild the APKs to get server logout and backup-off; old APKs keep working.
- Open risks: SEC-06, SEC-07, SEC-20…24, PAY-01…03.

## Next prompt
Prompt 3 in the progress plan (meal-plan payment, ACC-01).
