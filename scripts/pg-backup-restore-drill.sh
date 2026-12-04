#!/usr/bin/env bash
# PostgreSQL backup -> encrypt -> decrypt -> restore -> verify drill (Checkpoint E.4).
#
# SAFETY: runs ONLY against the disposable `ddp-pgtest` container (or $PGTEST_CONTAINER) and only creates and drops two
# databases whose names it generates (`ddp_e2e_<8 hex>` source, `ddp_drill_restore_<hex>` target). It never restores
# over an existing database, never touches `ddp_test`, the compose stack or any other database, and refuses to run when
# the container has volume mounts (i.e. is not obviously disposable). Credentials come from the environment and are
# never printed; the backup passphrase is generated in memory for the run and discarded.
#
#   Required env: PGTEST_PORT, PGTEST_USER, PGTEST_PASSWORD (same as scripts/e2e-isolated.sh)
#   Usage: PGTEST_PORT=.. PGTEST_USER=.. PGTEST_PASSWORD=.. scripts/pg-backup-restore-drill.sh
#
# Steps: seed a fictional source database (migrations + E2eFixtureSeeder) -> pg_dump -Fc ->
# AES-256 encrypt with a per-run passphrase -> checksum -> decrypt -> pg_restore into a NEW database -> verify
# (row counts per table, validated constraints, sequences, audit trigger, ledger-vs-balance reconciliation,
# application read of the restored data) -> drop both databases and remove the local files. Prints timings so RTO can
# be estimated for this dataset size (it is small; production timings must be measured on production-size data).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
: "${PGTEST_PORT:?}" "${PGTEST_USER:?}" "${PGTEST_PASSWORD:?}"
CONTAINER="${PGTEST_CONTAINER:-ddp-pgtest}"
HEX="$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
SRC="ddp_e2e_${HEX}"   # the fixture seeder only accepts ddp_e2e_<8 hex>
DST="ddp_drill_restore_${HEX}"
WORK="$(mktemp -d)"
CREATED=()

psql_c() { docker exec -e PGPASSWORD="$PGTEST_PASSWORD" "$CONTAINER" psql -v ON_ERROR_STOP=1 -U "$PGTEST_USER" "$@"; }
now_ms() { python3 -c 'import time;print(int(time.time()*1000))'; }

cleanup() {
  local rc=$?
  for db in "${CREATED[@]:-}"; do
    [ -n "$db" ] || continue
    case "$db" in ddp_e2e_[0-9a-f]*|ddp_drill_restore_*) psql_c -d postgres -qc "DROP DATABASE IF EXISTS \"$db\" WITH (FORCE)" >/dev/null 2>&1 || true ;; esac
  done
  rm -rf "$WORK"
  echo "cleanup: dropped ${#CREATED[@]} drill database(s), removed local files (exit $rc)"
  exit "$rc"
}
trap cleanup EXIT

[ "$(docker inspect -f '{{len .Mounts}}' "$CONTAINER")" = "0" ] || { echo "ABORT: $CONTAINER has volume mounts; not obviously disposable"; exit 2; }

echo "== 1. seed a fictional source database ($SRC)"
CREATED+=("$SRC")
psql_c -d postgres -qc "CREATE DATABASE \"$SRC\""
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$PGTEST_PORT" DB_DATABASE="$SRC" DB_USERNAME="$PGTEST_USER" DB_PASSWORD="$PGTEST_PASSWORD"
( cd "$ROOT/apps/api" && php artisan config:clear >/dev/null 2>&1 || true
  php artisan migrate --force --no-interaction >/dev/null
  php artisan db:seed --class=E2eFixtureSeeder --force --no-interaction >/dev/null )
SRC_COUNTS="$(psql_c -d "$SRC" -tAF'|' -c "select table_name from information_schema.tables where table_schema='public' and table_type='BASE TABLE' order by 1" | while read -r t; do echo "$t|$(psql_c -d "$SRC" -tAc "select count(*) from \"$t\"")"; done)"
echo "source tables: $(echo "$SRC_COUNTS" | wc -l), rows: $(echo "$SRC_COUNTS" | awk -F'|' '{s+=$2} END{print s}')"

echo "== 2. backup (pg_dump custom format) + AES-256 encryption + checksum"
PASS="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
t0=$(now_ms)
docker exec -e PGPASSWORD="$PGTEST_PASSWORD" "$CONTAINER" pg_dump -U "$PGTEST_USER" -Fc --no-owner --no-privileges "$SRC" > "$WORK/backup.dump"
t1=$(now_ms)
PASS="$PASS" openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:PASS -in "$WORK/backup.dump" -out "$WORK/backup.dump.enc"
sha256sum "$WORK/backup.dump.enc" | awk '{print $1}' > "$WORK/backup.sha256"
echo "backup: $(wc -c < "$WORK/backup.dump") bytes plain, $(wc -c < "$WORK/backup.dump.enc") bytes encrypted, dump $((t1 - t0)) ms, sha256 $(cut -c1-16 "$WORK/backup.sha256")..."
if grep -aq "E2E" "$WORK/backup.dump.enc"; then echo "FAIL: plaintext marker visible in the encrypted backup"; exit 4; fi

echo "== 3. integrity check, decrypt, restore into a NEW database ($DST)"
[ "$(sha256sum "$WORK/backup.dump.enc" | awk '{print $1}')" = "$(cat "$WORK/backup.sha256")" ] || { echo "FAIL: checksum mismatch"; exit 4; }
PASS="$PASS" openssl enc -d -aes-256-cbc -pbkdf2 -pass env:PASS -in "$WORK/backup.dump.enc" -out "$WORK/restore.dump"
CREATED+=("$DST")
psql_c -d postgres -qc "CREATE DATABASE \"$DST\""
t2=$(now_ms)
docker exec -i -e PGPASSWORD="$PGTEST_PASSWORD" "$CONTAINER" pg_restore -U "$PGTEST_USER" --no-owner --no-privileges --exit-on-error -d "$DST" < "$WORK/restore.dump"
t3=$(now_ms)
echo "restore: $((t3 - t2)) ms"

echo "== 4. verify the restored database"
DST_COUNTS="$(echo "$SRC_COUNTS" | cut -d'|' -f1 | while read -r t; do echo "$t|$(psql_c -d "$DST" -tAc "select count(*) from \"$t\"")"; done)"
[ "$SRC_COUNTS" = "$DST_COUNTS" ] && echo "PASS row counts identical for every table" || { echo "FAIL row counts differ"; diff <(echo "$SRC_COUNTS") <(echo "$DST_COUNTS") || true; exit 5; }
[ "$(psql_c -d "$DST" -tAc "select count(*) from pg_constraint where not convalidated")" = "0" ] && echo "PASS all constraints validated" || { echo "FAIL unvalidated constraints"; exit 5; }
[ "$(psql_c -d "$DST" -tAc "select count(*) from pg_trigger where tgname='audit_logs_guard_trigger'")" = "1" ] && echo "PASS audit immutability trigger restored" || { echo "FAIL audit trigger missing"; exit 5; }
# A restored sequence must be at or beyond the highest value in the column it feeds, otherwise the next insert collides.
BAD_SEQ=0; CHECKED=0
SEQ_LIST="$(psql_c -d "$DST" -tAF'|' -c "select t.relname, a.attname, n.nspname||'.\"'||s.relname||'\"' from pg_class s join pg_namespace n on n.oid=s.relnamespace join pg_depend d on d.objid=s.oid and d.deptype in ('a','i') join pg_class t on t.oid=d.refobjid join pg_attribute a on a.attrelid=t.oid and a.attnum=d.refobjsubid where s.relkind='S' and n.nspname='public'")"
while IFS='|' read -r tbl col seq; do
  [ -n "$tbl" ] || continue
  CHECKED=$((CHECKED + 1))
  max_v="$(psql_c -d "$DST" -tAc "select coalesce(max(\"$col\"),0) from \"$tbl\"")"
  last="$(psql_c -d "$DST" -tAc "select case when is_called then last_value else last_value - 1 end from $seq")"
  [ "$max_v" -le "$last" ] || { echo "sequence $seq ($last) is behind $tbl.$col max ($max_v)"; BAD_SEQ=$((BAD_SEQ + 1)); }
done <<< "$SEQ_LIST"
[ "$BAD_SEQ" = "0" ] && [ "$CHECKED" -gt 0 ] && echo "PASS $CHECKED sequences are at or beyond the highest value of their column" || { echo "FAIL sequences: $BAD_SEQ behind, $CHECKED checked"; exit 5; }
LEDGER_BAD="$(psql_c -d "$DST" -tAc "select count(*) from products p join lateral (select balance_after from stock_movements m where m.product_id=p.id order by m.id desc limit 1) l on true where p.stock_quantity <> l.balance_after")"
[ "$LEDGER_BAD" = "0" ] && echo "PASS stock ledger reconciles with balances ($LEDGER_BAD mismatches)" || { echo "FAIL $LEDGER_BAD product(s) where ledger and balance disagree"; exit 5; }
ORPHAN="$(psql_c -d "$DST" -tAc "select count(*) from order_items oi left join orders o on o.id=oi.order_id where o.id is null")"
[ "$ORPHAN" = "0" ] && echo "PASS no orphaned order items" || { echo "FAIL orphaned order items: $ORPHAN"; exit 5; }
# Application-level read against the restored data (Eloquent, not SQL), proving the app can use the restored database.
cat > "$WORK/read.php" <<'PHP'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u = App\Models\User::count(); $o = App\Models\Order::count(); $p = App\Models\Product::count(); $a = App\Models\AuditLog::count();
echo "app read: users=$u orders=$o products=$p audit_logs=$a\n";
exit($u > 0 && $p > 0 ? 0 : 6);
PHP
( cd "$ROOT/apps/api" && DB_DATABASE="$DST" php "$WORK/read.php" ) || { echo "FAIL application read of the restored database"; exit 6; }

echo "== result: PASSED. Timings (small fictional dataset): dump $((t1 - t0)) ms, restore $((t3 - t2)) ms."
