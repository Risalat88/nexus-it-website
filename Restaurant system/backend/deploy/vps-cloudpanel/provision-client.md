# Provision a client on the CloudPanel VPS (Option A)

One client = 1 Linux user, 1 PHP-FPM pool, 1 MariaDB 11.4 database, 1 `.env`, 1 Redis prefix. Server setup (Redis, phpredis, MariaDB 11.4) is in `README.md` §1.

## Before
- [ ] Client registered the domain in **their own** account, added it to **their own** Cloudflare, and invited us as a member.
- [ ] Cloudflare: proxied `A` record → VPS IP; SSL/TLS **Full (strict)**.
- [ ] Off-site target: one B2/S3 bucket (shared or per client) and an application key **limited to that bucket**. Backups go to `<bucket>/clients/<slug>/backups/`.
- [ ] Decide `slug` (3–16 chars, also the Linux user, DB name and Redis prefix), `setup_type`, `plan_tier`, `billing_cycle`; `mfs_mode` stays `trxid` unless the official API is contracted.
- [ ] Free RAM headroom for one more pool (table below).

## Run (as root)
```bash
OFFSITE_KEY_ID=… OFFSITE_SECRET=… OFFSITE_BUCKET=nexis-backups OFFSITE_REGION=us-west-004 \
OFFSITE_ENDPOINT=https://s3.us-west-004.backblazeb2.com \
./provision-site-env.sh --slug biryanibox --domain order.biryanibox.com.bd \
  --setup-type mobile_only --plan-tier starter_mobile_only --billing-cycle monthly \
  --repo git@github.com:you/nexis.git --pair "Risalat laptop"
```
Safe to re-run: it keeps `APP_KEY`, `DB_PASSWORD`, `BACKUP_ENCRYPTION_KEY`, the cron line, and the licence once the DCC has changed it. Leave out `--pair` on re-runs (a new key revokes the old one).

What it does: CloudPanel site + DB → `.env` (unique `APP_KEY`, `REDIS_PREFIX=<slug>_`, `CACHE_PREFIX=<slug>_cache_`, `AWS_ROOT=clients/<slug>`, `SETUP_TYPE`, `MFS_MODE`, `HOSTING_TYPE=vps_cloudpanel`) → `composer install` → `migrate` → initial `tenant_licenses` row → per-minute `schedule:run` cron → `hosting:check --verify-ledger` → one-time DCC pairing key.

## After
- [ ] `hosting:check` has no FAIL. Off-site shows PASS after the first nightly backup (or run `php artisan backup:database` now).
- [ ] Copy `BACKUP_ENCRYPTION_KEY` from `.env` to the password manager. Without it, backups cannot be restored.
- [ ] PHP-FPM pool (Site → PHP Settings): `pm = ondemand`, `pm.max_children` from the table, `pm.process_idle_timeout = 10s`, `pm.max_requests = 500`.
- [ ] SSL: CloudPanel → Site → SSL → Let's Encrypt (or a Cloudflare Origin cert).
- [ ] DCC: Add client → template = `setup_type`, hosting = VPS, paste domain + pairing key → Verify Handshake. Card is green.
- [ ] SMS/OTP gateway account and credits: the client's own. Note it in the DCC profile.
- [ ] Hybrid only: install the Client PC, sign in with the manager account, set the LAN/USB KOT printer.

## PHP-FPM sizing (`pm = ondemand`, ~60 MB per worker)
| VPS RAM | Reserve (OS, MariaDB, Redis) | RAM for PHP | Total workers | Clients | `max_children` per client |
|---|---|---|---|---|---|
| 2 GB | 1 GB | ~1 GB | ~16 | up to 4 | 4 |
| 4 GB | 1.5 GB | ~2.5 GB | ~40 | up to 10 | 4 (busy client: 6) |
| 8 GB | 2.5 GB | ~5.5 GB | ~90 | up to 20 | 4–6 (busy client: 8) |

`ondemand` means idle clients hold no workers. Size `innodb_buffer_pool_size` at ~25% of RAM.

## Upgrade triggers (4 GB → 8 GB → second VPS)
Watch them in the DCC VPS panel. Act when one holds for **3 days at peak hours** (lunch and dinner):

| Signal | Threshold | Where |
|---|---|---|
| Swap in use | > 20% sustained (> 50% = now) | DCC VPS panel, `free -m` |
| Worker queue lag | load > 1.5 × CPUs, or `max_children reached` in `/var/log/php*-fpm.log` | DCC `php_fpm_hint` |
| Queue backlog | oldest job waiting > 5 min | DCC Queue card |
| MariaDB lock waits | `Innodb_row_lock_waits` rising > 100/h, or `Innodb_row_lock_time_avg` > 50 ms | `SHOW GLOBAL STATUS LIKE 'Innodb_row_lock%'` |
| Disk | > 70% used (> 85% = now) | DCC, `df -h` |

Order of fixes: tune `max_children` → resize to 8 GB → move the busiest clients to a second VPS (re-run the script there, restore their backup, repoint Cloudflare).
