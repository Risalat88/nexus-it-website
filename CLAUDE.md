# CLAUDE.md — Hard Rules

## Stack
- Laravel 12 + MariaDB 11.4. No persistent WebSockets. Realtime: FCM push + 5–10s polling.
- Hosting: Primary is CloudPanel VPS (Option A: 1 isolated site/Linux user/DB/`.env` per client) with MariaDB 11.4 + Redis (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, live GPS hot key in Redis) and off-site S3/B2 encrypted backups; MUST fall back gracefully to WHM Reseller / shared hosting (MariaDB `jobs` + per-minute Cron, Eloquent trigger fallback, `order_gps_latest` DB table). Avoid spawning idle Supervisor workers per small tenant; default to `--stop-when-empty` Cron unless high-volume.

## Licensing, Cost & Maps
- Commercial Licensing: Hybrid Setup Fee + Monthly/Annual Subscription (`plan_tier`: `starter_mobile_only`|`pro_hybrid`|`private_buyout`, `status`: `active`|`grace`|`read_only_locked`). `read_only_locked` pauses *new* online orders only—in-flight deliveries complete, and accounting/history GET + CSV/PDF exports remain accessible.
- SMS OTP/credits and domain ownership stay client-scoped; default map is OpenStreetMap/Leaflet (`maps_provider`: `osm`|`google`).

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
