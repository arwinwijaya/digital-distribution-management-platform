#!/usr/bin/env bash
# Cleans up ONLY what an interrupted scripts/e2e-isolated.sh run created, using the state file it recorded.
# Safe by construction:
#   - the database name must match ^ddp_e2e_[0-9a-f]{8}$ (never ddp_test or any other database);
#   - a process is stopped only if it listens on one of the recorded ports AND started at or after the recorded run start
#     AND its command line references this repository or the recorded php -S port. Anything else is reported and left alone.
# Usage: PGTEST_USER=... scripts/e2e-cleanup.sh      (credentials only needed to drop the database)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
STATE_FILE="$ROOT/apps/web/test-results/e2e-run-state.env"
[ -f "$STATE_FILE" ] || { echo "no recorded run to clean up (nothing to do)"; exit 0; }
# shellcheck disable=SC1090
source "$STATE_FILE"
[[ "${DB:-}" =~ ^ddp_e2e_[0-9a-f]{8}$ ]] || { echo "state file has an unexpected database name; refusing"; exit 2; }

REPO_WIN="$(cygpath -w "$ROOT" 2>/dev/null || echo "$ROOT")"
for port in "$API_PORT" "$WEB_PORT" ${POOL_PORTS:-}; do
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

if [ -n "${PGTEST_USER:-}" ]; then
  docker exec "$CONTAINER" psql -U "$PGTEST_USER" -d postgres -c "DROP DATABASE IF EXISTS \"$DB\"" >/dev/null && echo "dropped $DB"
else
  echo "PGTEST_USER not set: database $DB NOT dropped"
fi
rm -f "$STATE_FILE"
