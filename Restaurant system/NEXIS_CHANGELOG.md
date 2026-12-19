# Nexis — Changelog

## 6a75dbc — Redesign, Cloudflare proxy trust, demo seeder
- New visual design for the storefront, Restaurant PC, DCC and Flutter apps (ember/turmeric palette, Bricolage + Figtree fonts, motion).
- Trust Cloudflare proxy ranges and localhost for client IP and https (`bootstrap/app.php`) + `CloudflareProxyTest`.
- `DemoSeeder`: sample dishes, test staff and a test rider (test PC only).
- Android build: `resValues` enabled, `kotlin.incremental=false`, `usb_serial` ^0.6.0.
- `APP_NAME=Nexis` in `.env.example`.

## 2026-12-20 — Security pass
- `desk/*` routes require hybrid setup and a Restaurant PC (`desk`) token.
- `POST /api/v1/auth/logout`; website Sign out button; Restaurant PC and Flutter sign-out revoke the server token.
- OTP tokens carry only their role ability; staff and Restaurant PC tokens expire after 30 days.
- Brute-force limits: 20 failed staff passwords/hour per account, void PIN lockout (5 per 15 min), rider delivery code 10/min, TrxID approval 30/min.
- SMS log redacts codes outside `APP_ENV=local`; DemoSeeder refuses outside local/testing; DCC `run_migrations` needs a backup under 26 h.
- Security headers on every response; website sign-in open redirect fixed.
- Restaurant PC: plain http only to local/LAN hosts; IPC trusted only from the bundled page (DCC too).
- Android: app backup disabled.
- DCC flaky timeout test fixed.

## 2026-12-20 — Architecture audit
- Added NEXIS_PROGRESS, NEXIS_CHANGELOG, NEXIS_HANDOFF, NEXIS_TEST_REGISTER, NEXIS_ARCHITECTURE_AUDIT and NEXIS_SECURITY_FINDINGS. No application code changed.

## Committed history (`git log`)
| Commit | Change |
|---|---|
| e429e89 | Client PC, DCC and Flutter apps; Manager app TrxID approval; UI refresh |
| a400f01 | Cron-driven scheduled jobs, encrypted backups, customer storefront PWA |
| 4cc793b | Order lifecycle, rider delivery, live GPS tracking, subscriptions |
| f087dd9 | MFS gateway contract with TrxID adapter and official API stub |
| 38bd517 | Restaurant schema, tamper-evident ledger, inventory quota APIs |
| cbb1b4d | Laravel 12 backend scaffold with MFS mode switch and system manifest |
| bd58396 · 7878ddc · 6ff6dd1 · 39bd6ec · 51983c0 | Nexis company website pages (same repository) |
