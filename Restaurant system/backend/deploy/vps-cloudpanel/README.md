# VPS (CloudPanel) — one isolated site per client

Each client gets its own CloudPanel site: its own Linux user, PHP-FPM pool, MariaDB database and `.env`. Nothing is shared between clients except the Redis server, which every site must key with its own prefix.

## 1. Server (once)
- CloudPanel with **MariaDB 11.4** (chosen at install), PHP 8.4.
- Redis: `apt install redis-server`, then in `/etc/redis/redis.conf` set `bind 127.0.0.1 ::1`, `maxmemory 256mb`, `maxmemory-policy allkeys-lru`, then `systemctl restart redis-server`.
- Check that phpredis is loaded: `php8.4 -m | grep redis`.

## 2. Per client site
CloudPanel → Add Site → PHP Site, PHP 8.4, root directory `public`. Create the database and user in the site's Databases tab; the user needs ALL on its own database, which includes the TRIGGER privilege.

PHP-FPM pool (Site → PHP Settings / pool). Use `ondemand` so idle sites hold no RAM:
```
pm = ondemand
pm.max_children = 5          ; about (RAM for PHP ÷ 60 MB) ÷ number of sites; e.g. 4 GB VPS, 15 sites → 4–6
pm.process_idle_timeout = 10s
pm.max_requests = 500
```
In the Nginx vhost, set `client_max_body_size 10m;`. The app already trusts Cloudflare's IP ranges.

`.env` (on top of `.env.example`):
```
APP_ENV=production
APP_DEBUG=false
DB_CONNECTION=mariadb
CACHE_STORE=redis
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_PREFIX=CLIENTSLUG_      # REQUIRED and unique per client: every site shares one Redis
QUEUE_SUPERVISED=false        # true only with supervisor-queue.conf (high-volume clients)
```

Deploy:
```
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:cache && php artisan route:cache
```

Cron (Site → Cron Jobs, every minute). This one line runs the queue drain, quota-lock release, morning prep, GPS prune and backup:
```
* * * * * /usr/bin/php8.4 /home/CLIENT_USER/htdocs/DOMAIN/artisan schedule:run >> /dev/null 2>&1
```

After the first cron minute: `php artisan hosting:check --verify-ledger` (exit code 1 = something FAILED).

## 3. Off-site encrypted backups (SEC-04)
`composer require league/flysystem-aws-s3-v3`, then:
```
BACKUP_ENCRYPTION_KEY=        # php -r "echo base64_encode(random_bytes(32));"  keep a copy OFF the server
BACKUP_DUMP_BINARY=mariadb-dump
BACKUP_OFFSITE_DISK=s3
AWS_ACCESS_KEY_ID=            # B2: application key ID, restricted to this client's bucket
AWS_SECRET_ACCESS_KEY=        # B2: application key
AWS_DEFAULT_REGION=           # B2: e.g. us-west-004
AWS_BUCKET=                   # one bucket per client
AWS_ENDPOINT=                 # B2 only: https://s3.us-west-004.backblazeb2.com
AWS_USE_PATH_STYLE_ENDPOINT=false
```
A backup counts as off-site only after the uploaded size is confirmed; `backup_runs.storage` then reads `s3` or `b2`. If the upload fails, the run fails and the local copy is kept. With no off-site disk configured, the run warns and `hosting:check` shows WARN.

## 4. Domain and DNS
The client owns the domain and the Cloudflare account; we are added as a member. Point a proxied A record at the VPS IP and set SSL/TLS to **Full (strict)**, using CloudPanel's Let's Encrypt certificate or a Cloudflare Origin certificate. SMS sender credits and OTP gateway accounts are also the client's own.

## 5. High-volume clients only
See `supervisor-queue.conf`: a single worker. Do not add workers for small clients; an idle worker per site wastes RAM across 15+ sites.
