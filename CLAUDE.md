# CLAUDE.md — Hard Rules

## Stack
- Laravel 12 + MariaDB 11.4 on cPanel/LiteSpeed shared hosting.
- NO Redis, Supervisor, or persistent WebSockets.
- Queues: MariaDB `database` jobs driven by cPanel Cron. Realtime: FCM push + 5–10s polling.

## Clients
- One unified codebase, toggled by `GET /api/v1/system/manifest` → `setup_type`:
  - `mobile_only`: 0 PC + Customer Web/PWA + 3 Flutter apps.
  - `hybrid`: 1 Client Electron PC (React 18 / Vite / Tailwind / better-sqlite3) + 2 Flutter apps.
- The Developer PC Electron DCC is strictly separate from client apps.

## Payments
- Single `.env` switch: `MFS_MODE=trxid|official_api` (mutually exclusive).
- `official_api` stays hidden/commented/404 until enabled.
- TrxID approval exists ONLY inside the Manager App / Client PC.

## Accounting
- Tamper-evident double-entry ledger.
- MariaDB triggers where supported; otherwise Eloquent immutability guards + hash-chained audit logs.
- Period locks. Voids only via reversal entries with Manager-PIN / dual approval.
- DCC has ZERO financial-edit access.

## Coding Rules
- Follow existing repo conventions; minimal diffs.
- No extra docs, comments, or summaries unless requested.
- Output only created/changed file paths and code.
