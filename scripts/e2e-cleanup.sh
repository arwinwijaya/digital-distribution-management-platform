#!/usr/bin/env bash
# Cleans up ONLY what an interrupted/crashed scripts/e2e-isolated.sh run left behind. Idempotent and conservative:
#   1. The decision comes from the run manifest (scripts/e2e-lifecycle.js `decide`), never from guesswork such as "no port is
#      listening yet". While the run's owner process is alive and the run is not terminal (provisioning, migrating, seeding,
#      starting, running, collecting, stopping) this script REFUSES and touches nothing.
#   2. A process is stopped only if it was recorded by the run (or listens on a recorded port), started at or after the run
#      start, and its command line references this repository or the recorded php -S port. Anything else is reported and
#      left alone.
#   3. The database must match ^ddp_e2e_[0-9a-f]{8}$ (never ddp_test or any other name) and is dropped ONLY when nothing is
#      connected to it. Connections are never terminated and the drop is never forced: if sessions remain the database is
#      left intact and the blocker is reported (exit 3).
# Usage: PGTEST_USER=... scripts/e2e-cleanup.sh [run id]     (credentials only needed to drop the database)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
STATE_DIR="$ROOT/apps/web/test-results"
LOCK_DIR="$STATE_DIR/e2e-active.lock"
LIFE_JS="$(cygpath -m "$ROOT/scripts/e2e-lifecycle.js" 2>/dev/null || echo "$ROOT/scripts/e2e-lifecycle.js")"
RUN_ID="${1:-$(cat "$LOCK_DIR/run" 2>/dev/null || true)}"
[ -n "$RUN_ID" ] || { echo "no recorded run to clean up (nothing to do)"; exit 0; }
[[ "$RUN_ID" =~ ^[0-9a-f]{8}$ ]] || { echo "unexpected run id; refusing"; exit 2; }
RUN_DIR="$STATE_DIR/e2e-runs/$RUN_ID"
RUN_DIR_NODE="$(cygpath -m "$RUN_DIR" 2>/dev/null || echo "$RUN_DIR")"
[ -f "$RUN_DIR/manifest.json" ] || { echo "no manifest for run $RUN_ID (nothing to do)"; exit 0; }

set +e
decision="$(node "$LIFE_JS" decide "$RUN_DIR_NODE")"; rc=$?
set -e
echo "decision: $decision"
case "$decision" in
  *ALREADY_CLEANED*) rm -rf "$LOCK_DIR"; exit 0;;
  *'"CLEAN"'*) ;;
  *) echo "refusing to clean run $RUN_ID: see the reason above. Nothing was touched."; exit 10;;
esac

json() { node -e "const m=require(process.argv[1]);console.log(eval('m.'+process.argv[2]))" "$(cygpath -m "$RUN_DIR/manifest.json")" "$1"; }
DB="$(json db)"; CONTAINER="$(json dbServer.container)"; STARTED="$(json startedAt)"
API_PORT="$(json ports.api)"; WEB_PORT="$(json ports.web)"; POOL_PORTS="$(json 'ports.pool.join(" ")')"
[[ "$DB" =~ ^ddp_e2e_[0-9a-f]{8}$ ]] || { echo "manifest has an unexpected database name; refusing"; exit 2; }

REPO_WIN="$(cygpath -w "$ROOT" 2>/dev/null || echo "$ROOT")"
for port in "$API_PORT" "$WEB_PORT" $POOL_PORTS; do
  powershell -NoProfile -Command "
    \$started = [datetime]::Parse('$STARTED').ToUniversalTime()
    \$conn = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue | Select-Object -First 1
    if (-not \$conn) { Write-Output 'port $port: nothing listening'; exit 0 }
    \$p = Get-CimInstance Win32_Process -Filter ('ProcessId=' + \$conn.OwningProcess)
    \$cmd = [string]\$p.CommandLine
    \$young = \$p.CreationDate.ToUniversalTime() -ge \$started.AddSeconds(-5)
    \$mine = \$cmd -like '*${REPO_WIN}*' -or \$cmd -like '*127.0.0.1:$port*'
    if (\$young -and \$mine) { Stop-Process -Id \$p.ProcessId -Force; Write-Output ('port $port: stopped PID ' + \$p.ProcessId) }
    else { Write-Output ('port $port: PID ' + \$p.ProcessId + ' NOT stopped (young=' + \$young + ', repo-match=' + \$mine + ')') }"
done

if [ -z "${PGTEST_USER:-}" ]; then echo "PGTEST_USER not set: database $DB NOT dropped"; exit 3; fi
psql_pg() { docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres "$@"; }
for _ in $(seq 1 10); do
  sessions="$(psql_pg -Atc "select count(*) from pg_stat_activity where datname='$DB'" 2>/dev/null || echo '?')"
  if [ "$sessions" = "0" ] && psql_pg -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null 2>&1; then
    node "$LIFE_JS" cleanup "$RUN_DIR_NODE" DONE "dropped $DB by e2e-cleanup.sh"
    rm -rf "$LOCK_DIR"; echo "dropped $DB"; exit 0
  fi
  sleep 2
done
node "$LIFE_JS" cleanup "$RUN_DIR_NODE" BLOCKED "database $DB still has connections; left intact"
echo "BLOCKED: $DB still has connections (not terminated, not forced). Sessions:"
psql_pg -Atc "select pid, application_name, state, backend_start from pg_stat_activity where datname='$DB'" || true
exit 3
