# Nexis — Changelog

## Unreleased (uncommitted on `backend-mfs-mode`)
- New visual design for the storefront, Restaurant PC, DCC and Flutter apps (ember/turmeric palette, Bricolage + Figtree fonts, motion).
- Trust Cloudflare proxy ranges and localhost for client IP and https (`bootstrap/app.php`) + `CloudflareProxyTest`.
- `DemoSeeder`: sample dishes, test staff and a test rider (test PC only).
- Android build: `resValues` enabled, `kotlin.incremental=false`, `usb_serial` ^0.6.0.
- `APP_NAME=Nexis` in `.env.example`.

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
