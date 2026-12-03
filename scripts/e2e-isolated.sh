#!/usr/bin/env bash
# Browser E2E against a fully isolated stack (QA-4). NEVER touches the live compose stack or its database.
#
#   - database: a NEW throw-away `ddp_e2e_<8hex>` database created inside the disposable `ddp-pgtest` container
#     (tmpfs, separate credentials). Only that exact database is dropped at the end.
#   - API: php built-in server on 127.0.0.1:$E2E_API_PORT; web: `next dev` on 127.0.0.1:$E2E_WEB_PORT.
#   - notifications/payments disabled; fictional seeded data only (E2eFixtureSeeder refuses any other database).
#   - Playwright refuses any base URL that is not these ports (see apps/web/e2e/isolated/guard.ts).
#   - Resource-aware: refuses to start below E2E_MIN_FREE_MB of free RAM, runs ONE headless worker unless told
#     otherwise, and records everything it creates in apps/web/test-results/e2e-run-state.env so an interrupted run
#     can be cleaned up with scripts/e2e-cleanup.sh (which verifies process identity before touching anything).
#
# Required env: PGTEST_PORT, PGTEST_USER, PGTEST_PASSWORD  (the isolated PostgreSQL container).
# Optional env: E2E_API_PORT (8091), E2E_WEB_PORT (3101), E2E_MIN_FREE_MB (4096), E2E_WORKERS (1), E2E_API_WORKERS (3),
#               PGTEST_CONTAINER.
# Usage: PGTEST_PORT=50407 PGTEST_USER=... PGTEST_PASSWORD=... scripts/e2e-isolated.sh [playwright args]
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${PGTEST_PORT:?}" "${PGTEST_USER:?}" "${PGTEST_PASSWORD:?}"
API_PORT="${E2E_API_PORT:-8091}"
WEB_PORT="${E2E_WEB_PORT:-3101}"
CONTAINER="${PGTEST_CONTAINER:-ddp-pgtest}"
MIN_FREE_MB="${E2E_MIN_FREE_MB:-4096}"
WORKERS="${E2E_WORKERS:-1}"
API_WORKERS="${E2E_API_WORKERS:-3}"
POOL_PORTS=()
for i in $(seq 1 "$API_WORKERS"); do POOL_PORTS+=($((API_PORT + i))); done
DB="ddp_e2e_$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
RUN_ID="${DB#ddp_e2e_}"
STATE_DIR="$ROOT/apps/web/test-results"
STATE_FILE="$STATE_DIR/e2e-run-state.env"
LOG_DIR="$STATE_DIR/e2e-logs"

case "$API_PORT$WEB_PORT" in *8080*|*8000*) echo "refusing live-looking port"; exit 2;; esac
[[ "$DB" =~ ^ddp_e2e_[0-9a-f]{8}$ ]] || { echo "bad database name"; exit 2; }

# Resource preflight (MSYS exposes MemFree in kB). Abort before creating anything.
free_mb=$(awk '/^MemFree:/ {printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || echo 0)
echo "preflight: free RAM ${free_mb} MB (minimum ${MIN_FREE_MB} MB), workers=${WORKERS}, run=${RUN_ID}"
if [ "${free_mb:-0}" -lt "$MIN_FREE_MB" ]; then echo "refusing to start: not enough free memory (set E2E_MIN_FREE_MB to override knowingly)"; exit 4; fi
for port in "$API_PORT" "$WEB_PORT" "${POOL_PORTS[@]}"; do
  if netstat -ano 2>/dev/null | grep -E ":${port}[[:space:]].*LISTENING" >/dev/null; then echo "port $port is already in use; not touching it"; exit 5; fi
done

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$PGTEST_PORT" DB_DATABASE="$DB" DB_USERNAME="$PGTEST_USER" DB_PASSWORD="$PGTEST_PASSWORD"
export APP_DEBUG=false CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array TELESCOPE_ENABLED=false POS_WRITES_ENABLED=true WHATSAPP_ENABLED=false
export NEXT_TELEMETRY_DISABLED=1
export CORS_ALLOWED_ORIGINS="http://127.0.0.1:${WEB_PORT},http://localhost:${WEB_PORT}"
export E2E_ISOLATED=1 E2E_API_URL="http://127.0.0.1:${API_PORT}/api" E2E_BASE_URL="http://127.0.0.1:${WEB_PORT}"

mkdir -p "$STATE_DIR" "$LOG_DIR"
PIDS=()
winpid() { cat "/proc/$1/winpid" 2>/dev/null || echo "$1"; }
write_state() {
  { echo "RUN_ID=$RUN_ID"; echo "DB=$DB"; echo "CONTAINER=$CONTAINER"; echo "API_PORT=$API_PORT"; echo "WEB_PORT=$WEB_PORT"
    echo "STARTED=$(date -u +%Y-%m-%dT%H:%M:%SZ)"; echo "WINPIDS=${WINPIDS:-}"; echo "POOL_PORTS=\"${POOL_PORTS[*]}\""; } >"$STATE_FILE"
}
cleanup() {
  # Keep diagnostics (logs, test-results) - only processes and the DB created by THIS run are removed.
  for pid in "${PIDS[@]:-}"; do
    [ -n "$pid" ] || continue
    taskkill //PID "$(winpid "$pid")" //T //F >/dev/null 2>&1 || kill "$pid" 2>/dev/null || true
  done
  # Drop ONLY the database this run created (name validated above).
  docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null 2>&1 || true
  rm -f "$STATE_FILE"
}
trap cleanup EXIT INT TERM

write_state
docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres -c "CREATE DATABASE \"$DB\"" >/dev/null
cd "$ROOT/apps/api"
php artisan config:clear >/dev/null 2>&1 || true
# Effective-connection proof: what Laravel itself resolves, not what we intended. Abort on any mismatch.
effective="$(php artisan db:show --json 2>/dev/null | grep -o '"database":"[^"]*"' | head -1 | cut -d'"' -f4 || true)"
echo "effective database seen by Laravel: ${effective:-<unresolved>}"
[ "$effective" = "$DB" ] || { echo "ABORT: Laravel does not point at $DB"; exit 3; }
php artisan migrate --force --no-interaction >/dev/null
php artisan db:seed --class=E2eFixtureSeeder --force --no-interaction >/dev/null
php artisan config:clear >/dev/null 2>&1 || true

# The built-in server is single-threaded and, without opcache, re-compiles Laravel on every request (~3.5 s/request on the
# reference host, ~0.5-1.2 s with it). Code does not change during a run, so timestamps need not be revalidated.
# It also cannot serve a browser's parallel calls (measured 5-27 s queueing per request), so N backends sit behind a tiny
# least-busy proxy on the public E2E API port (scripts/e2e-api-pool.js).
for bport in "${POOL_PORTS[@]}"; do
  php -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -S "127.0.0.1:${bport}" -t public public/index.php >"$LOG_DIR/api-$RUN_ID-$bport.log" 2>&1 &
  PIDS+=($!)
done
node "$ROOT/scripts/e2e-api-pool.js" "$API_PORT" "${POOL_PORTS[@]}" >"$LOG_DIR/api-pool-$RUN_ID.log" 2>&1 &
PIDS+=($!)
cd "$ROOT/apps/web"
NEXT_PUBLIC_API_URL="$E2E_API_URL" npx next dev -H 127.0.0.1 -p "$WEB_PORT" >"$LOG_DIR/web-$RUN_ID.log" 2>&1 &
PIDS+=($!)
WINPIDS="$(for p in "${PIDS[@]}"; do winpid "$p"; done | tr '\n' ',')"
write_state

wait_for() { # url label attempts
  for _ in $(seq 1 "$3"); do curl -sf "$1" >/dev/null && { echo "ready: $2"; return 0; }; sleep 2; done
  echo "NOT READY: $2 (see $LOG_DIR)"; return 1
}
wait_for "http://127.0.0.1:${API_PORT}/api/health" "API" 45
wait_for "http://127.0.0.1:${WEB_PORT}/login" "web (first compile)" 90
echo "free RAM after startup: $(awk '/^MemFree:/ {printf "%d", $2/1024}' /proc/meminfo) MB"

npx playwright test -c playwright.isolated.config.ts --workers="$WORKERS" "$@"
