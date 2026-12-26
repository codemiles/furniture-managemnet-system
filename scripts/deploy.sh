#!/usr/bin/env bash
set -Eeuo pipefail

# Live app folder on cPanel (/home/logeachi/app.rahimaenterprise.com)
# Cloned repo path on cPanel: /home/logeachi/repositories/furniture-erp
LIVE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$LIVE_DIR"

COMMIT="${1:-unknown}"
if [ "$COMMIT" = "unknown" ] && command -v git >/dev/null 2>&1 && [ -d "/home/logeachi/repositories/furniture-erp/.git" ]; then
    COMMIT="$(git -C /home/logeachi/repositories/furniture-erp rev-parse --short HEAD 2>/dev/null || echo "unknown")"
elif [ "$COMMIT" = "unknown" ] && command -v git >/dev/null 2>&1 && [ -d ".git" ]; then
    COMMIT="$(git rev-parse --short HEAD 2>/dev/null || echo "unknown")"
fi

chmod 755 "$LIVE_DIR" "$LIVE_DIR/public" 2>/dev/null || true
mkdir -p storage/logs storage/app
DEPLOY_LOG="$LIVE_DIR/storage/logs/deploy.log"

# Resolve PHP 8.3 CLI (/opt/alt/php83/usr/bin/php -> cPanel ea-php83 -> php)
if [ -x "/opt/alt/php83/usr/bin/php" ]; then
    PHP="/opt/alt/php83/usr/bin/php"
elif [ -x "/opt/cpanel/ea-php83/root/usr/bin/php" ]; then
    PHP="/opt/cpanel/ea-php83/root/usr/bin/php"
elif command -v php >/dev/null 2>&1; then
    PHP="$(command -v php)"
else
    PHP="php"
fi

# Ensure Composer uses the selected PHP binary
export PATH="$(dirname "$PHP"):$PATH"

# Resolve Composer binary (composer -> /opt/cpanel/composer/bin/composer)
if command -v composer >/dev/null 2>&1; then
    COMPOSER="$(command -v composer)"
elif [ -x "/opt/cpanel/composer/bin/composer" ]; then
    COMPOSER="/opt/cpanel/composer/bin/composer"
elif [ -x "/usr/local/bin/composer" ]; then
    COMPOSER="/usr/local/bin/composer"
else
    COMPOSER="composer"
fi

CURRENT_STEP="initialization"

log_msg() {
    local ts
    ts="$(TZ='Asia/Dhaka' date '+%Y-%m-%d %H:%M:%S' 2>/dev/null || date '+%Y-%m-%d %H:%M:%S')"
    echo "[$ts] $1" | tee -a "$DEPLOY_LOG"
}

on_error() {
    local exit_code=$?
    set +e
    log_msg "ERROR (exit ${exit_code}): Deploy failed at step ${CURRENT_STEP} (commit: ${COMMIT})"
    "$PHP" artisan up >>"$DEPLOY_LOG" 2>&1 || true
    "$PHP" artisan erp:deploy-notify failed --step="${CURRENT_STEP}" --commit="${COMMIT}" >>"$DEPLOY_LOG" 2>&1 || true
    exit "$exit_code"
}

trap on_error ERR

log_msg "=== Starting deployment for commit ${COMMIT} in ${LIVE_DIR} (PHP: ${PHP}, Composer: ${COMPOSER}) ==="

CURRENT_STEP="artisan down"
log_msg "[1/6] Turning on maintenance mode..."
"$PHP" artisan down --retry=30 >>"$DEPLOY_LOG" 2>&1

CURRENT_STEP="pre-deploy database backup"
log_msg "[2/6] Running safety database backup (erp:backup-local --type=db)..."
"$PHP" artisan erp:backup-local --type=db >>"$DEPLOY_LOG" 2>&1

CURRENT_STEP="composer install"
log_msg "[3/6] Installing production Composer packages..."
"$COMPOSER" install --no-dev --optimize-autoloader --no-interaction >>"$DEPLOY_LOG" 2>&1
rm -rf "$LIVE_DIR/vendor/mpdf/mpdf/ttfonts" 2>/dev/null || true

CURRENT_STEP="database migrations"
log_msg "[4/6] Running database migrations (migrate --force)..."
"$PHP" artisan migrate --force >>"$DEPLOY_LOG" 2>&1

CURRENT_STEP="cache rebuild"
log_msg "[5/6] Rebuilding production caches (optimize, filament:optimize, icons:cache)..."
"$PHP" artisan optimize:clear >>"$DEPLOY_LOG" 2>&1
"$PHP" artisan optimize >>"$DEPLOY_LOG" 2>&1
"$PHP" artisan filament:optimize >>"$DEPLOY_LOG" 2>&1
"$PHP" artisan icons:cache >>"$DEPLOY_LOG" 2>&1

CURRENT_STEP="artisan up"
log_msg "[6/6] Turning off maintenance mode..."
"$PHP" artisan up >>"$DEPLOY_LOG" 2>&1

DEPLOY_TIME="$(TZ='Asia/Dhaka' date '+%Y-%m-%d %H:%M:%S' 2>/dev/null || date '+%Y-%m-%d %H:%M:%S')"
log_msg "Deployed ${COMMIT} at ${DEPLOY_TIME}"
"$PHP" artisan erp:deploy-notify success --commit="${COMMIT}" >>"$DEPLOY_LOG" 2>&1 || true
