#!/usr/bin/env bash
# Browser E2E against a fully isolated stack (QA-4). NEVER touches the live compose stack or its database.
#
#   - database: a NEW throw-away `ddp_e2e_<8hex>` database created inside the disposable `ddp-pgtest` container
#     (tmpfs, separate credentials). Only that exact database is dropped at the end, and only once nothing is connected.
#   - API: N `php -S` backends behind scripts/e2e-api-pool.js on 127.0.0.1:$E2E_API_PORT; web: `next dev` on
#     127.0.0.1:$E2E_WEB_PORT.
#   - notifications/payments disabled; fictional seeded data only (E2eFixtureSeeder refuses any other database).
#   - Playwright refuses any base URL that is not these ports (see apps/web/e2e/isolated/guard.ts).
#   - Resource-aware: refuses to start below E2E_MIN_FREE_MB of free RAM, runs ONE headless worker unless told otherwise.
#
# Lifecycle (scripts/e2e-lifecycle.js owns the manifest and every cleanup decision):
#   PRE_FLIGHT > PROVISIONING > INITIALIZING > STARTING > READY > RUNNING > COLLECTING > STOPPING > CLEANUP > COMPLETED|FAILED|INTERRUPTED
#   apps/web/test-results/e2e-runs/<run id>/manifest.json records run id, git baseline, database, ports, runner and process
#   identity, phase history, result and cleanup status (no credentials). Reports (results.json, junit.xml) are written
#   into that same per-run directory so a stale report from an earlier run can never be mistaken for this one.
#   apps/web/test-results/e2e-active.lock (a directory) allows ONE run at a time. The exit code is Playwright's own.
#   An external script must never clean a run whose owner is alive: use scripts/e2e-cleanup.sh, which asks the manifest.
#
# Required env: PGTEST_PORT, PGTEST_USER, PGTEST_PASSWORD  (the isolated PostgreSQL container).
# Optional env: E2E_API_RATE_LIMIT (600 requests/min/user for the throw-away stack only), E2E_API_PORT (8091), E2E_WEB_PORT (3101), E2E_MIN_FREE_MB (4096), E2E_WORKERS (1), E2E_API_WORKERS (3),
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
LOCK_DIR="$STATE_DIR/e2e-active.lock"
RUN_DIR="$STATE_DIR/e2e-runs/$RUN_ID"
LOG_DIR="$STATE_DIR/e2e-logs"
LIFE_JS="$(cygpath -m "$ROOT/scripts/e2e-lifecycle.js" 2>/dev/null || echo "$ROOT/scripts/e2e-lifecycle.js")"
RUN_DIR_NODE="$(cygpath -m "$RUN_DIR" 2>/dev/null || echo "$RUN_DIR")"

case "$API_PORT$WEB_PORT" in *8080*|*8000*) echo "refusing live-looking port"; exit 2;; esac
[[ "$DB" =~ ^ddp_e2e_[0-9a-f]{8}$ ]] || { echo "bad database name"; exit 2; }

life() { node "$LIFE_JS" "$@"; }
winpid() { cat "/proc/$1/winpid" 2>/dev/null || echo "$1"; }
psql_pg() { docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres "$@"; }

# ---- single active run -------------------------------------------------------------------------------------------------
mkdir -p "$STATE_DIR" "$LOG_DIR" "$STATE_DIR/e2e-runs"
if ! mkdir "$LOCK_DIR" 2>/dev/null; then
  other="$(cat "$LOCK_DIR/run" 2>/dev/null || echo unknown)"
  if [ -f "$STATE_DIR/e2e-runs/$other/manifest.json" ] && life decide "$(cygpath -m "$STATE_DIR/e2e-runs/$other")" >/dev/null 2>&1; then
    echo "run $other left resources behind (its owner is gone). Run scripts/e2e-cleanup.sh first; nothing was started."; exit 7
  fi
  echo "another isolated E2E run ($other) is active; refusing to start a second one."; exit 6
fi
echo "$RUN_ID" >"$LOCK_DIR/run"

PIDS=()
CURRENT_PHASE="PRE_FLIGHT"
DB_CREATED=0
PW_EXIT=""
INTERRUPTED=0
phase() { CURRENT_PHASE="$1"; life phase "$RUN_DIR_NODE" "$1" || true; echo "[phase] $1"; }

drop_database() { # orderly: wait for connections to end; NEVER terminate backends or force the drop
  local attempt sessions
  for attempt in $(seq 1 10); do
    sessions="$(psql_pg -Atc "select count(*) from pg_stat_activity where datname='$DB'" 2>/dev/null || echo '?')"
    if [ "$sessions" = "0" ] && psql_pg -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null 2>&1; then return 0; fi
    sleep 2
  done
  return 1
}

finish() {
  local code=$?
  trap - EXIT INT TERM
  [ -n "$PW_EXIT" ] && code="$PW_EXIT"
  local failed_phase=""
  [ -z "$PW_EXIT" ] && failed_phase="$CURRENT_PHASE"
  phase STOPPING
  local pid w n
  for pid in "${PIDS[@]:-}"; do # only processes this run started
    [ -n "$pid" ] || continue
    w="$(winpid "$pid")"
    taskkill //PID "$w" //T //F >/dev/null 2>&1 || kill "$pid" 2>/dev/null || true
  done
  for pid in "${PIDS[@]:-}"; do
    [ -n "$pid" ] || continue
    w="$(winpid "$pid")"
    for n in $(seq 1 15); do tasklist //FI "PID eq $w" //NH 2>/dev/null | grep -q " $w " || break; sleep 1; done
  done
  phase CLEANUP
  local cleaned=1
  if [ "$DB_CREATED" = "1" ]; then
    if drop_database; then life cleanup "$RUN_DIR_NODE" DONE "dropped $DB" || true
    else cleaned=0; life cleanup "$RUN_DIR_NODE" BLOCKED "database $DB still has connections; left intact" || true
      echo "CLEANUP BLOCKED: $DB still has connections and was left intact. Re-run scripts/e2e-cleanup.sh after its owners exit."; fi
  else life cleanup "$RUN_DIR_NODE" DONE "no database was created" || true; fi
  if [ "$INTERRUPTED" = "1" ]; then code=130; fi
  life result "$RUN_DIR_NODE" "$code" "$failed_phase" || true
  if [ "$INTERRUPTED" = "1" ]; then phase INTERRUPTED; elif [ "$code" != "0" ]; then phase FAILED; else phase COMPLETED; fi
  life summary "$RUN_DIR_NODE" || true
  [ "$cleaned" = "1" ] && rm -rf "$LOCK_DIR"
  exit "$code"
}
trap finish EXIT
trap 'INTERRUPTED=1; exit 130' INT TERM

life init "$RUN_DIR_NODE" "$RUN_ID" "$DB" "$CONTAINER" "$API_PORT" "$WEB_PORT" "${POOL_PORTS[*]}" "$(winpid $$)"

# ---- PRE_FLIGHT: resources and ports (MSYS exposes MemFree in kB). Nothing has been created yet. ----------------------
free_mb=$(awk '/^MemFree:/ {printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || echo 0)
echo "preflight: free RAM ${free_mb} MB (minimum ${MIN_FREE_MB} MB), workers=${WORKERS}, run=${RUN_ID}"
if [ "${free_mb:-0}" -lt "$MIN_FREE_MB" ]; then echo "refusing to start: not enough free memory (set E2E_MIN_FREE_MB to override knowingly)"; exit 4; fi
for port in "$API_PORT" "$WEB_PORT" "${POOL_PORTS[@]}"; do
  if netstat -ano 2>/dev/null | grep -E ":${port}[[:space:]].*LISTENING" >/dev/null; then echo "port $port is already in use; not touching it"; exit 5; fi
done

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$PGTEST_PORT" DB_DATABASE="$DB" DB_USERNAME="$PGTEST_USER" DB_PASSWORD="$PGTEST_PASSWORD"
export APP_DEBUG=false CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array TELESCOPE_ENABLED=false POS_WRITES_ENABLED=true WHATSAPP_ENABLED=false
# One fictional account drives many specs inside a single minute; the production limit (60/min/user, default in
# config/api.php) would make the run measure the limiter instead of the product. The production default is untouched.
export API_RATE_LIMIT_PER_MINUTE="${E2E_API_RATE_LIMIT:-600}"
export NEXT_TELEMETRY_DISABLED=1
export CORS_ALLOWED_ORIGINS="http://127.0.0.1:${WEB_PORT},http://localhost:${WEB_PORT}"
export E2E_ISOLATED=1 E2E_API_URL="http://127.0.0.1:${API_PORT}/api" E2E_BASE_URL="http://127.0.0.1:${WEB_PORT}" E2E_RUN_DIR="$RUN_DIR_NODE"

# ---- PROVISIONING: the database ----------------------------------------------------------------------------------------
phase PROVISIONING
DB_CREATED=1 # set BEFORE the statement so a half-finished creation is still cleaned up by this run
psql_pg -c "CREATE DATABASE \"$DB\"" >/dev/null
cd "$ROOT/apps/api"
php artisan config:clear >/dev/null 2>&1 || true
# Effective-connection proof: what Laravel itself resolves, not what we intended. Abort on any mismatch.
effective="$(php artisan db:show --json 2>/dev/null | grep -o '"database":"[^"]*"' | head -1 | cut -d'"' -f4 || true)"
echo "effective database seen by Laravel: ${effective:-<unresolved>}"
[ "$effective" = "$DB" ] || { echo "ABORT: Laravel does not point at $DB"; exit 3; }

# ---- INITIALIZING: schema and fixtures ---------------------------------------------------------------------------------
phase INITIALIZING
php artisan migrate --force --no-interaction >/dev/null
if php artisan migrate:status --no-interaction 2>/dev/null | grep -q "Pending"; then echo "ABORT: migrations are still pending after migrate"; exit 3; fi
echo "ready: migrations complete"
php artisan db:seed --class=E2eFixtureSeeder --force --no-interaction >/dev/null
php artisan config:clear >/dev/null 2>&1 || true

# ---- STARTING: servers -------------------------------------------------------------------------------------------------
phase STARTING
# The built-in server is single-threaded and, without OPcache, re-compiles Laravel on every request. Measured on the
# reference host (php 8.3 ZTS, Windows, sequential, no browser): GET /api/health 1.7 s growing to 5 s over 25 requests
# without OPcache versus ~0.1 s flat with it; authenticated endpoints 1.9-15 s versus 0.15-0.22 s.
# `-d opcache.enable_cli=1` alone does NOTHING when the extension is not loaded (here php.ini has `;zend_extension=opcache`),
# which is exactly how every earlier run silently ran without OPcache. So the extension is loaded explicitly when needed
# and the run ABORTS if OPcache is still not active (E2E_ALLOW_NO_OPCACHE=1 overrides knowingly; results will be unreliable).
# Code does not change during a run, so timestamps need not be revalidated.
# A single php -S also cannot serve a browser's parallel calls, so N backends sit behind a tiny least-busy proxy on the
# public E2E API port (scripts/e2e-api-pool.js).
OPCACHE_FLAGS=(-d opcache.enable_cli=1 -d opcache.validate_timestamps=0)
php -r 'exit(extension_loaded("Zend OPcache") ? 0 : 1);' || OPCACHE_FLAGS=(-d zend_extension=opcache "${OPCACHE_FLAGS[@]}")
if php "${OPCACHE_FLAGS[@]}" -r 'exit((function_exists("opcache_get_status") && (opcache_get_status(false)["opcache_enabled"] ?? false)) ? 0 : 1);'; then
  echo "ready: OPcache active for the API servers"
elif [ "${E2E_ALLOW_NO_OPCACHE:-0}" = "1" ]; then
  echo "WARNING: OPcache is NOT active; API latency will be 10-50x higher and results unreliable"
else
  echo "ABORT: OPcache cannot be enabled for php -S (set E2E_ALLOW_NO_OPCACHE=1 to run anyway)"; exit 3
fi
for bport in "${POOL_PORTS[@]}"; do
  php "${OPCACHE_FLAGS[@]}" -S "127.0.0.1:${bport}" -t public public/index.php >"$LOG_DIR/api-$RUN_ID-$bport.log" 2>&1 &
  PIDS+=($!); life proc "$RUN_DIR_NODE" "php-$bport" "$(winpid $!)" || true
done
node "$ROOT/scripts/e2e-api-pool.js" "$API_PORT" "${POOL_PORTS[@]}" >"$LOG_DIR/api-pool-$RUN_ID.log" 2>&1 &
PIDS+=($!); life proc "$RUN_DIR_NODE" api-pool "$(winpid $!)" || true
cd "$ROOT/apps/web"
NEXT_PUBLIC_API_URL="$E2E_API_URL" npx next dev -H 127.0.0.1 -p "$WEB_PORT" >"$LOG_DIR/web-$RUN_ID.log" 2>&1 &
PIDS+=($!); life proc "$RUN_DIR_NODE" next-dev "$(winpid $!)" || true

wait_for() { # url label attempts  (bounded retries, no blind sleeps)
  for _ in $(seq 1 "$3"); do curl -sf "$1" >/dev/null && { echo "ready: $2"; return 0; }; sleep 2; done
  echo "NOT READY: $2 (see $LOG_DIR)"; return 1
}
for bport in "${POOL_PORTS[@]}"; do wait_for "http://127.0.0.1:${bport}/api/health" "API backend :${bport}" 45; done
wait_for "http://127.0.0.1:${API_PORT}/api/health" "API pool" 15
wait_for "http://127.0.0.1:${WEB_PORT}/login" "web (first compile)" 90

# Test authentication + seed completion: the fictional seeded admin can sign in and the fixture product exists.
token="$(curl -s -X POST -H 'Content-Type: application/json' -H 'Accept: application/json' -d '{"email":"ratna.sari@ddp.test","password":"password123"}' "$E2E_API_URL/auth/login" | grep -o '"token":"[^"]*"' | head -1 | cut -d'"' -f4 || true)"
[ -n "$token" ] || { echo "NOT READY: fixture sign-in failed (seed or auth problem)"; exit 3; }
curl -sf -H "Authorization: Bearer $token" -H 'Accept: application/json' "$E2E_API_URL/pos/lookup?code=E2E-TEH" >/dev/null || { echo "NOT READY: seeded fixture product E2E-TEH not found"; exit 3; }
echo "ready: fixture sign-in and seeded data"
# Expected API configuration: the web origin must be allowed by the API (CORS), otherwise every browser call fails.
curl -s -o /dev/null -D - -X OPTIONS -H "Origin: http://127.0.0.1:${WEB_PORT}" -H 'Access-Control-Request-Method: GET' -H 'Access-Control-Request-Headers: authorization' "$E2E_API_URL/auth/me" \
  | tr -d '\r' | grep -qi "^access-control-allow-origin: http://127.0.0.1:${WEB_PORT}" || { echo "NOT READY: API does not allow the web origin (CORS)"; exit 3; }
echo "ready: API allows the web origin"
unset token
echo "free RAM after startup: $(awk '/^MemFree:/ {printf "%d", $2/1024}' /proc/meminfo) MB"
phase READY

# ---- RUNNING: the browser suite. Its exit code is the run's exit code (never masked by cleanup). -----------------------
phase RUNNING
set +e
npx playwright test -c playwright.isolated.config.ts --workers="$WORKERS" "$@"
PW_EXIT=$?
set -e
phase COLLECTING
echo "playwright exit code: $PW_EXIT  (reports: $RUN_DIR_NODE)"
exit "$PW_EXIT"
