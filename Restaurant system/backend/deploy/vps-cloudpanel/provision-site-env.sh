#!/usr/bin/env bash
# Provision (or re-run safely on) one isolated Nexis client site on a CloudPanel VPS. Run as root.
#
#   OFFSITE_KEY_ID=… OFFSITE_SECRET=… OFFSITE_BUCKET=… OFFSITE_REGION=us-west-004 \
#   OFFSITE_ENDPOINT=https://s3.us-west-004.backblazeb2.com \
#   ./provision-site-env.sh --slug biryanibox --domain order.biryanibox.com.bd \
#       --setup-type mobile_only --plan-tier starter_mobile_only [--mfs-mode trxid] \
#       [--billing-cycle monthly] [--repo git@github.com:you/nexis.git] [--pair "Risalat laptop"]
#
# Secrets never come from flags or this file: off-site keys come from the environment, everything else is generated.
# Re-running keeps APP_KEY, DB password, backup key and the licence once the DCC has managed it.
set -euo pipefail

PHP=8.4 MFS_MODE=trxid BILLING=monthly REDIS_DB="" REPO="" PAIR="" VHOST="Laravel 12"
SLUG="" DOMAIN="" SETUP="" TIER=""
die() { echo "ERROR: $*" >&2; exit 1; }
say() { echo "==> $*"; }

while [[ $# -gt 0 ]]; do
  case "$1" in
    --slug) SLUG=$2 ;; --domain) DOMAIN=$2 ;; --setup-type) SETUP=$2 ;; --plan-tier) TIER=$2 ;;
    --mfs-mode) MFS_MODE=$2 ;; --billing-cycle) BILLING=$2 ;; --php) PHP=$2 ;; --redis-db) REDIS_DB=$2 ;;
    --repo) REPO=$2 ;; --pair) PAIR=$2 ;; --vhost-template) VHOST=$2 ;;
    *) die "unknown option $1" ;;
  esac
  shift 2
done

[[ $EUID -eq 0 ]] || die "run as root"
command -v clpctl >/dev/null || die "clpctl not found: this is not a CloudPanel server"
[[ $SLUG =~ ^[a-z][a-z0-9]{2,15}$ ]] || die "--slug: 3-16 lowercase letters/digits, starting with a letter"
[[ $DOMAIN =~ ^([a-z0-9-]+\.)+[a-z]{2,}$ ]] || die "--domain: e.g. order.example.com"
[[ $SETUP =~ ^(mobile_only|hybrid)$ ]] || die "--setup-type: mobile_only | hybrid"
[[ $TIER =~ ^(starter_mobile_only|pro_hybrid|private_buyout)$ ]] || die "--plan-tier: starter_mobile_only | pro_hybrid | private_buyout"
[[ $MFS_MODE =~ ^(trxid|official_api)$ ]] || die "--mfs-mode: trxid | official_api"
[[ $BILLING =~ ^(monthly|annual)$ ]] || die "--billing-cycle: monthly | annual"
[[ -z $REDIS_DB || $REDIS_DB =~ ^([0-9]|1[0-5])$ ]] || die "--redis-db: 0-15"
for v in OFFSITE_KEY_ID OFFSITE_SECRET OFFSITE_BUCKET OFFSITE_REGION OFFSITE_ENDPOINT; do
  [[ ${!v:-} != *[[:space:]\\]* ]] || die "$v must not contain spaces or backslashes"
done

APP=/home/$SLUG/htdocs/$DOMAIN
ENV_FILE=$APP/.env
as_site() { runuser -l "$SLUG" -c "cd '$APP' && $*"; }
artisan() { as_site "php$PHP artisan $*"; }
rand() { openssl rand -hex "$1"; }

env_get() { grep -m1 "^$1=" "$ENV_FILE" 2>/dev/null | cut -d= -f2- | sed 's/^"//; s/"$//' || true; }
env_set() {
  local tmp; tmp=$(mktemp)
  awk -v k="$1" -v v="$2" '$0 ~ "^"k"=" {print k"="v; d=1; next} {print} END {if (!d) print k"="v}' "$ENV_FILE" >"$tmp"
  cat "$tmp" >"$ENV_FILE"; rm -f "$tmp"
}
env_default() { [[ -n "$(env_get "$1")" ]] || env_set "$1" "$2"; } # secrets: set once, never rotated by a re-run

# 1. Site: Linux user + PHP-FPM pool + Nginx vhost (root = public via the Laravel template).
if [[ -d /home/$SLUG ]]; then
  say "site user $SLUG exists, skipping site:add"
else
  say "creating CloudPanel site $DOMAIN (user $SLUG, PHP $PHP)"
  clpctl site:add:php --domainName="$DOMAIN" --phpVersion="$PHP" --vhostTemplate="$VHOST" \
    --siteUser="$SLUG" --siteUserPassword="$(rand 24)" # reset it in CloudPanel if SSH/SFTP is ever needed
fi

# 2. Code.
if [[ ! -f $APP/artisan ]]; then
  [[ -n $REPO ]] || die "no app in $APP: upload the backend there or pass --repo"
  say "cloning $REPO"
  rm -rf "$APP.tmp"
  runuser -l "$SLUG" -c "git clone --depth 1 '$REPO' '$APP.tmp'"
  SRC=$APP.tmp; [[ -f $APP.tmp/backend/artisan ]] && SRC=$APP.tmp/backend # monorepo: the Laravel app lives in backend/
  runuser -u "$SLUG" -- cp -a "$SRC/." "$APP/"
  rm -rf "$APP.tmp"
fi
[[ -f $ENV_FILE ]] || runuser -u "$SLUG" -- cp "$APP/.env.example" "$ENV_FILE"
chmod 600 "$ENV_FILE"; chown "$SLUG:$SLUG" "$ENV_FILE"

# 3. Database: one MariaDB 11.4 DB + user per client (ALL on its own DB includes TRIGGER).
if [[ -z "$(env_get DB_PASSWORD)" ]]; then
  DBPASS=$(rand 24)
  say "creating database $SLUG"
  clpctl db:add --domainName="$DOMAIN" --databaseName="$SLUG" --databaseUserName="$SLUG" --databaseUserPassword="$DBPASS" \
    || die "db:add failed. If database $SLUG already exists, reset its user's password in CloudPanel and put it in DB_PASSWORD, then re-run."
  env_set DB_PASSWORD "$DBPASS"
fi

# 4. .env: per-client settings (always re-applied) and secrets (generated once).
say "writing $ENV_FILE"
env_set APP_NAME "$SLUG"
env_set APP_ENV production
env_set APP_DEBUG false
env_set APP_URL "https://$DOMAIN"
env_set DB_CONNECTION mariadb
env_set DB_HOST 127.0.0.1
env_set DB_PORT 3306
env_set DB_DATABASE "$SLUG"
env_set DB_USERNAME "$SLUG"
env_set HOSTING_TYPE vps_cloudpanel
env_set SETUP_TYPE "$SETUP"
env_set MFS_MODE "$MFS_MODE"
env_set CACHE_STORE redis
env_set QUEUE_CONNECTION redis
env_set SESSION_DRIVER database
env_set REDIS_CLIENT phpredis
env_set REDIS_PREFIX "${SLUG}_"
env_set CACHE_PREFIX "${SLUG}_cache_"
if [[ -n $REDIS_DB ]]; then env_set REDIS_DB "$REDIS_DB"; env_set REDIS_CACHE_DB "$REDIS_DB"; fi
env_default QUEUE_SUPERVISED false
env_default BACKUP_DUMP_BINARY mariadb-dump
env_default BACKUP_ENCRYPTION_KEY "$(openssl rand -base64 32)"
if [[ -n ${OFFSITE_BUCKET:-} ]]; then
  env_set BACKUP_OFFSITE_DISK s3
  env_set AWS_ACCESS_KEY_ID "${OFFSITE_KEY_ID:?OFFSITE_KEY_ID is required with OFFSITE_BUCKET}"
  env_set AWS_SECRET_ACCESS_KEY "${OFFSITE_SECRET:?OFFSITE_SECRET is required with OFFSITE_BUCKET}"
  env_set AWS_DEFAULT_REGION "${OFFSITE_REGION:?OFFSITE_REGION is required with OFFSITE_BUCKET}"
  env_set AWS_BUCKET "$OFFSITE_BUCKET"
  env_set AWS_ENDPOINT "${OFFSITE_ENDPOINT:-}"
  env_set AWS_ROOT "clients/$SLUG" # backups land in <bucket>/clients/<slug>/backups/
else
  [[ -n "$(env_get BACKUP_OFFSITE_DISK)" ]] || echo "WARNING: no OFFSITE_* given: backups stay on this server only (hosting:check will WARN)."
fi

# 5. Build, key, schema.
say "composer install"
as_site "composer install --no-dev --optimize-autoloader --no-interaction"
if [[ -n "$(env_get BACKUP_OFFSITE_DISK)" && ! -d $APP/vendor/league/flysystem-aws-s3-v3 ]]; then
  as_site "composer require league/flysystem-aws-s3-v3 --update-no-dev --no-interaction"
fi
[[ -n "$(env_get APP_KEY)" ]] || artisan "key:generate --force"
artisan "migrate --force"
artisan "config:cache"
artisan "route:cache"

# 6. Licence: first values only. Once the DCC has changed it (updated_by_dcc_at set), a re-run leaves it alone.
MONTHS=$([[ $BILLING == annual ]] && echo 12 || echo 1)
as_site "TIER=$TIER BILLING=$BILLING MONTHS=$MONTHS php$PHP artisan tinker" <<'PHP'
$l = App\Models\TenantLicense::current();
if ($l->updated_by_dcc_at) {
    echo "licence: kept (managed by DCC)\n";
} else {
    $tier = getenv('TIER');
    $l->forceFill(['plan_tier' => $tier, 'billing_cycle' => getenv('BILLING'), 'status' => 'active', 'grace_ends_at' => null,
        'paid_until' => $tier === 'private_buyout' ? null : ($l->paid_until ?? now()->addMonthsNoOverflow((int) getenv('MONTHS')))])->save();
    echo 'licence: '.$tier.', '.getenv('BILLING').', paid until '.($l->paid_until?->toDateString() ?? 'n/a')."\n";
}
PHP

# 7. Cron: one per-minute schedule:run per site (queue drain with --stop-when-empty, locks, backups, heartbeat).
CRON="* * * * * /usr/bin/php$PHP $APP/artisan schedule:run >> /dev/null 2>&1"
if crontab -u "$SLUG" -l 2>/dev/null | grep -Fqx "$CRON"; then
  say "cron already registered"
else
  say "registering cron"
  { crontab -u "$SLUG" -l 2>/dev/null || true; echo "$CRON"; } | crontab -u "$SLUG" -
fi

# 8. Health: one manual tick writes the cron heartbeat, then the full check (exit 1 = something FAILED).
artisan "schedule:run" >/dev/null || true
say "hosting:check"
artisan "hosting:check --verify-ledger" || echo "hosting:check reported FAIL above: fix before go-live."

# 9. DCC pairing: only when asked, because issuing a key for the same name revokes the old one.
if [[ -n $PAIR ]]; then
  say "DCC pairing key for \"$PAIR\" (shown once; paste into the Diagnostics PC with domain $DOMAIN)"
  artisan "dcc:rotate-key $(printf '%q' "$PAIR")"
fi

say "done: https://$DOMAIN ($SETUP, $TIER, MFS $MFS_MODE)"
