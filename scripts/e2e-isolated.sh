#!/usr/bin/env bash
# Browser E2E against a fully isolated stack (QA-4). NEVER touches the live compose stack or its database.
#
#   - database: a NEW throw-away `ddp_e2e_<8hex>` database created inside the disposable `ddp-pgtest` container
#     (tmpfs, separate credentials). Only that exact database is dropped at the end.
#   - API: php built-in server on 127.0.0.1:$E2E_API_PORT; web: `next dev` on 127.0.0.1:$E2E_WEB_PORT.
#   - notifications/payments disabled; fictional seeded data only (E2eFixtureSeeder refuses any other database).
#   - Playwright refuses any base URL that is not these ports (see apps/web/e2e/isolated/guard.ts).
#
# Required env: PGTEST_PORT, PGTEST_USER, PGTEST_PASSWORD  (the isolated PostgreSQL container).
# Usage: PGTEST_PORT=50407 PGTEST_USER=... PGTEST_PASSWORD=... scripts/e2e-isolated.sh [playwright args]
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${PGTEST_PORT:?}" "${PGTEST_USER:?}" "${PGTEST_PASSWORD:?}"
API_PORT="${E2E_API_PORT:-8091}"
WEB_PORT="${E2E_WEB_PORT:-3101}"
CONTAINER="${PGTEST_CONTAINER:-ddp-pgtest}"
DB="ddp_e2e_$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"

case "$API_PORT$WEB_PORT" in *8080*|*8000*) echo "refusing live-looking port"; exit 2;; esac
[[ "$DB" =~ ^ddp_e2e_[0-9a-f]{8}$ ]] || { echo "bad database name"; exit 2; }

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$PGTEST_PORT" DB_DATABASE="$DB" DB_USERNAME="$PGTEST_USER" DB_PASSWORD="$PGTEST_PASSWORD"
export APP_DEBUG=false CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array TELESCOPE_ENABLED=false POS_WRITES_ENABLED=true WHATSAPP_ENABLED=false
export CORS_ALLOWED_ORIGINS="http://127.0.0.1:${WEB_PORT},http://localhost:${WEB_PORT}"
export E2E_ISOLATED=1 E2E_API_URL="http://127.0.0.1:${API_PORT}/api" E2E_BASE_URL="http://127.0.0.1:${WEB_PORT}"

PIDS=()
cleanup() {
  for pid in "${PIDS[@]:-}"; do kill "$pid" 2>/dev/null || true; done
  # Drop ONLY the database this run created (name validated above).
  docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres -c "CREATE DATABASE \"$DB\"" >/dev/null
cd "$ROOT/apps/api"
echo "isolated database: $(php artisan tinker --execute='echo config("database.connections.pgsql.database");' 2>/dev/null | tail -1)"
php artisan migrate --force --no-interaction >/dev/null
php artisan db:seed --class=E2eFixtureSeeder --force --no-interaction >/dev/null
php artisan config:clear >/dev/null 2>&1 || true

php -S "127.0.0.1:${API_PORT}" -t public public/index.php >/tmp/e2e-api.log 2>&1 &
PIDS+=($!)
cd "$ROOT/apps/web"
NEXT_PUBLIC_API_URL="$E2E_API_URL" npx next dev -H 127.0.0.1 -p "$WEB_PORT" >/tmp/e2e-web.log 2>&1 &
PIDS+=($!)

for _ in $(seq 1 90); do
  curl -sf "http://127.0.0.1:${API_PORT}/api/health" >/dev/null && curl -sf "http://127.0.0.1:${WEB_PORT}/login" >/dev/null && break
  sleep 2
done
curl -sf "http://127.0.0.1:${API_PORT}/api/health" >/dev/null || { echo "API did not start"; exit 1; }

npx playwright test -c playwright.isolated.config.ts "$@"
