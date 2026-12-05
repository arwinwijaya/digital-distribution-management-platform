#!/usr/bin/env bash
# Representative BUSINESS-DATA backup -> encrypt -> decrypt -> restore -> verify drill.
#
# Replaces the earlier technical drill (scripts/pg-backup-restore-drill.sh: tiny dataset, 0 orders) with a synthetic but
# representative dataset produced through the real application services (see scripts/drill/seed-business-data.php), a
# row-level reconciliation of business figures before and after (scripts/drill/reconcile.sql) and read/write smoke tests of
# the application running on the RESTORED database (scripts/drill/smoke-restored.php).
#
# SAFETY: runs ONLY against the disposable `ddp-pgtest` container (or $PGTEST_CONTAINER) on 127.0.0.1/localhost, and only
# creates/drops two databases whose names it generates (`ddp_bizdrill_<8 hex>` source, `ddp_bizdrill_restore_<same hex>`
# target). It never restores over an existing database, never touches `ddp_test`, the compose stack (container
# `digital-distribution-management-platform-db-1`, port 8080) or any other database, refuses to run when the container has
# volume mounts or does not publish its port on 127.0.0.1, and never prints credentials. The backup passphrase, the
# application key and the JWT secret are generated in memory for the run and discarded. The only server it starts is a
# `php -S` on a free 127.0.0.1 port pointing at the restored database, stopped on exit.
#
#   Credentials (env, never printed):  DB_HOST DB_PORT DB_USERNAME DB_PASSWORD   (or PGTEST_PORT/PGTEST_USER/PGTEST_PASSWORD)
#   Optional:  DRILL_SCALE=1.0  (dataset size factor)   DRILL_OUT_DIR=<dir> (keep figures + seed summary there)
#              DRILL_SKIP_IDEMPOTENCY=1 (skip the seed re-run check)   PGTEST_CONTAINER=ddp-pgtest
#   Usage:     source <file exporting DB_*> ; scripts/pg-business-restore-drill.sh
#
# Exit code: 0 only when every check passed; 1 on any mismatch/failed check; 2 on a refused (unsafe) environment.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DRILL="$ROOT/scripts/drill"
PG_HOST="${DB_HOST:-127.0.0.1}"
PG_PORT="${DB_PORT:-${PGTEST_PORT:-}}"
PG_USER="${DB_USERNAME:-${PGTEST_USER:-}}"
PG_PASS="${DB_PASSWORD:-${PGTEST_PASSWORD:-}}"
[ -n "$PG_PORT" ] && [ -n "$PG_USER" ] && [ -n "$PG_PASS" ] || { echo "ABORT: DB_PORT, DB_USERNAME and DB_PASSWORD (or PGTEST_*) are required"; exit 2; }
CONTAINER="${PGTEST_CONTAINER:-ddp-pgtest}"
SCALE="${DRILL_SCALE:-1.0}"
HEX="$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
SRC="ddp_bizdrill_${HEX}"
DST="ddp_bizdrill_restore_${HEX}"
WORK="$(mktemp -d)"
WORK_W="$(cygpath -m "$WORK" 2>/dev/null || echo "$WORK")"
CREATED=()
SERVER_PID=""
FAILS=0
export PGPASSWORD="$PG_PASS"

psql_c() { docker exec -e PGPASSWORD "$CONTAINER" psql -v ON_ERROR_STOP=1 -U "$PG_USER" "$@"; }
psql_in() { docker exec -i -e PGPASSWORD "$CONTAINER" psql -v ON_ERROR_STOP=1 -U "$PG_USER" "$@"; }   # reads SQL from stdin
ms() { date +%s%3N; }
fmt_ms() { awk -v m="$1" 'BEGIN { printf "%.1f s", m / 1000 }'; }
fail() { echo "FAIL: $*"; FAILS=$((FAILS + 1)); }
pass() { echo "PASS: $*"; }

stop_server() {
  [ -n "$SERVER_PID" ] || return 0
  local winpid=""
  [ -r "/proc/$SERVER_PID/winpid" ] && winpid="$(cat "/proc/$SERVER_PID/winpid")"
  kill "$SERVER_PID" 2>/dev/null || true
  [ -n "$winpid" ] && taskkill //PID "$winpid" //F //T >/dev/null 2>&1 || true
  SERVER_PID=""
}

cleanup() {
  local rc=$?
  stop_server
  for db in "${CREATED[@]:-}"; do
    [ -n "$db" ] || continue
    case "$db" in ddp_bizdrill_[0-9a-f]*|ddp_bizdrill_restore_[0-9a-f]*) psql_c -d postgres -qc "DROP DATABASE IF EXISTS \"$db\" WITH (FORCE)" >/dev/null 2>&1 || true ;; esac
  done
  local left
  left="$(psql_c -d postgres -tAc "select count(*) from pg_database where datname like 'ddp_bizdrill%'" 2>/dev/null || echo '?')"
  if [ -n "${DRILL_OUT_DIR:-}" ] && [ -d "$WORK" ]; then
    mkdir -p "$DRILL_OUT_DIR" && cp -f "$WORK"/figures.* "$WORK"/seed-summary.json "$WORK"/schema.diff "$WORK"/smoke.log "$DRILL_OUT_DIR"/ 2>/dev/null || true
  fi
  rm -rf "$WORK"
  echo "cleanup: stopped the smoke server, dropped ${#CREATED[@]} drill database(s) ($left ddp_bizdrill* database(s) remain), removed local files (exit $rc)"
  exit "$rc"
}
trap cleanup EXIT

# ------------------------------------------------------------------ safety preconditions
case "$PG_HOST" in 127.0.0.1|localhost) ;; *) echo "ABORT: DB_HOST must be 127.0.0.1 or localhost"; exit 2 ;; esac
case "$CONTAINER" in digital-distribution-management-platform-*) echo "ABORT: refusing to use the compose stack container"; exit 2 ;; esac
docker inspect "$CONTAINER" >/dev/null 2>&1 || { echo "ABORT: container $CONTAINER not found"; exit 2; }
[ "$(docker inspect -f '{{len .Mounts}}' "$CONTAINER")" = "0" ] || { echo "ABORT: $CONTAINER has volume mounts; not obviously disposable"; exit 2; }
docker port "$CONTAINER" 5432/tcp | grep -q "^127\.0\.0\.1:${PG_PORT}\$" || { echo "ABORT: $CONTAINER does not publish 5432 on 127.0.0.1:$PG_PORT"; exit 2; }
[ "$PG_PORT" != "5432" ] || { echo "ABORT: port 5432 is not the disposable test port"; exit 2; }
for db in "$SRC" "$DST"; do
  [ "$(psql_c -d postgres -tAc "select count(*) from pg_database where datname = '$db'")" = "0" ] || { echo "ABORT: database $db already exists"; exit 2; }
done

# Application environment: isolated database, throw-away secrets, nothing else shared with the dev stack.
export DB_CONNECTION=pgsql DB_HOST="$PG_HOST" DB_PORT="$PG_PORT" DB_USERNAME="$PG_USER" DB_PASSWORD="$PG_PASS"
export APP_KEY="base64:$(openssl rand -base64 32)" JWT_SECRET="$(openssl rand -hex 32)"
export APP_DEBUG=false CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array SESSION_DRIVER=array LOG_CHANNEL=stderr
export TELESCOPE_ENABLED=false WHATSAPP_ENABLED=false BCRYPT_ROUNDS=4 API_RATE_LIMIT_PER_MINUTE=100000
export APP_CONFIG_CACHE="$WORK_W/no-config-cache.php"
unset POS_WRITES_ENABLED

echo "== 0. environment: container=$CONTAINER host=$PG_HOST scale=$SCALE source=$SRC target=$DST"
echo "   postgres: $(psql_c -d postgres -tAc 'show server_version')  php: $(php -r 'echo PHP_VERSION;')  host: $(uname -s)"

# ------------------------------------------------------------------ 1. create + migrate + base seeders
echo "== 1. create the source database, migrate and run the base seeders (RBAC matrix, role users, POS seller)"
CREATED+=("$SRC")
psql_c -d postgres -qc "CREATE DATABASE \"$SRC\""
export DB_DATABASE="$SRC"
t_a=$(ms)
( cd "$ROOT/apps/api"
  php artisan migrate --force --no-interaction >/dev/null
  php artisan db:seed --class=DatabaseSeeder --force --no-interaction >/dev/null
  php artisan pos:provision-seller --no-interaction >/dev/null )
t_b=$(ms)
echo "migrate + base seeders: $(fmt_ms $((t_b - t_a)))"

# ------------------------------------------------------------------ 2. seed the business data through the real services
echo "== 2. seed synthetic business data through the real application services (in-process HTTP kernel)"
t_c=$(ms)
php -d memory_limit=2G "$DRILL/seed-business-data.php" --scale="$SCALE" --summary="$WORK_W/seed-summary.json"
t_d=$(ms)
SEED_MS=$((t_d - t_c))
echo "seed: $(fmt_ms "$SEED_MS")"

# ------------------------------------------------------------------ 3. PRE-backup reconciliation
echo "== 3. PRE-backup reconciliation figures"
t_e=$(ms)
psql_in -d "$SRC" -At -F'|' -f - < "$DRILL/reconcile.sql" > "$WORK/figures.pre.txt"
t_f=$(ms)
RECON_MS=$((t_f - t_e))
PRE_LINES="$(wc -l < "$WORK/figures.pre.txt")"
echo "reconciliation: $PRE_LINES figures in $(fmt_ms "$RECON_MS")"
BAD_PRE="$(awk -F'|' '$1 ~ /^invariant\./ && $2 != "0"' "$WORK/figures.pre.txt")"
if [ -z "$BAD_PRE" ]; then pass "all $(grep -c '^invariant\.' "$WORK/figures.pre.txt") invariants hold on the source (0 violations)"; else fail "source invariants violated:"; echo "$BAD_PRE"; fi
grep '^rows\.' "$WORK/figures.pre.txt" > "$WORK/figures.rows.pre.txt"
echo "dataset: $(awk -F'|' '{s+=$2} END{print s}' "$WORK/figures.rows.pre.txt") rows in $(wc -l < "$WORK/figures.rows.pre.txt") tables"
for k in count.users count.outlets count.products count.orders.b2b count.orders.pos count.invoices count.payments count.payment_reversals count.deliveries count.stock_movements count.pos_refunds count.credit_limits count.audit_logs cancel.orders cancel.compensation.rows; do
  echo "   $k = $(grep "^$k|" "$WORK/figures.pre.txt" | cut -d'|' -f2)"
done

if [ "${DRILL_SKIP_IDEMPOTENCY:-0}" != "1" ]; then
  echo "== 3b. idempotency: run the seed again over the same database; nothing may change"
  t_g=$(ms)
  php -d memory_limit=2G "$DRILL/seed-business-data.php" --scale="$SCALE" --rerun >/dev/null
  t_h=$(ms)
  psql_in -d "$SRC" -At -F'|' -f - < "$DRILL/reconcile.sql" > "$WORK/figures.rerun.txt"
  if diff -q "$WORK/figures.pre.txt" "$WORK/figures.rerun.txt" >/dev/null; then pass "seed re-run changed nothing (all $PRE_LINES figures, incl. per-table content hashes, identical); re-run took $(fmt_ms $((t_h - t_g)))"; else fail "seed re-run changed the data"; diff "$WORK/figures.pre.txt" "$WORK/figures.rerun.txt" | head -20 || true; fi
fi

# ------------------------------------------------------------------ 4. backup + encryption
echo "== 4. backup (pg_dump -Fc) + AES-256 encryption + checksum"
PASS_PHRASE="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
t1=$(ms)
docker exec -e PGPASSWORD "$CONTAINER" pg_dump -U "$PG_USER" -Fc --no-owner --no-privileges "$SRC" > "$WORK/backup.dump"
t2=$(ms)
PASS_PHRASE="$PASS_PHRASE" openssl enc -aes-256-cbc -pbkdf2 -salt -pass env:PASS_PHRASE -in "$WORK/backup.dump" -out "$WORK/backup.dump.enc"
t3=$(ms)
sha256sum "$WORK/backup.dump.enc" | awk '{print $1}' > "$WORK/backup.sha256"
DUMP_BYTES="$(wc -c < "$WORK/backup.dump")"; ENC_BYTES="$(wc -c < "$WORK/backup.dump.enc")"
SRC_DB_BYTES="$(psql_c -d "$SRC" -tAc 'select pg_database_size(current_database())')"
echo "source database size: $SRC_DB_BYTES bytes; dump (custom, compressed): $DUMP_BYTES bytes in $(fmt_ms $((t2 - t1))); encrypted: $ENC_BYTES bytes in $(fmt_ms $((t3 - t2))); sha256 $(cut -c1-16 "$WORK/backup.sha256")..."
grep -aq "stock_movements" "$WORK/backup.dump" || fail "positive control: table name not visible in the plain dump TOC"
if grep -aq "stock_movements" "$WORK/backup.dump.enc"; then fail "plaintext marker visible in the encrypted backup"; else pass "no plaintext marker in the encrypted backup (positive control present in the plain dump)"; fi

# ------------------------------------------------------------------ 5. verify, decrypt, restore into a NEW database
echo "== 5. verify checksum, decrypt, restore into a NEW database ($DST)"
[ "$(sha256sum "$WORK/backup.dump.enc" | awk '{print $1}')" = "$(cat "$WORK/backup.sha256")" ] && pass "checksum of the encrypted backup verified" || { fail "checksum mismatch"; exit 1; }
t4=$(ms)
PASS_PHRASE="$PASS_PHRASE" openssl enc -d -aes-256-cbc -pbkdf2 -pass env:PASS_PHRASE -in "$WORK/backup.dump.enc" -out "$WORK/restore.dump"
t5=$(ms)
cmp -s "$WORK/backup.dump" "$WORK/restore.dump" && pass "decrypted dump is byte-identical to the original dump" || fail "decrypted dump differs from the original"
CREATED+=("$DST")
psql_c -d postgres -qc "CREATE DATABASE \"$DST\""
t6=$(ms)
docker exec -i -e PGPASSWORD "$CONTAINER" pg_restore -U "$PG_USER" --no-owner --no-privileges --exit-on-error -d "$DST" < "$WORK/restore.dump"
t7=$(ms)
DST_DB_BYTES="$(psql_c -d "$DST" -tAc 'select pg_database_size(current_database())')"
echo "decrypt: $(fmt_ms $((t5 - t4)));  restore (pg_restore, single job, includes index builds): $(fmt_ms $((t7 - t6)));  restored database size: $DST_DB_BYTES bytes"

# ------------------------------------------------------------------ 6. POST-restore reconciliation and structural verification
echo "== 6. POST-restore reconciliation and structural verification"
t8=$(ms)
psql_in -d "$DST" -At -F'|' -f - < "$DRILL/reconcile.sql" > "$WORK/figures.post.txt"
t9=$(ms)
if diff -u "$WORK/figures.pre.txt" "$WORK/figures.post.txt" > "$WORK/figures.diff"; then
  pass "all $(wc -l < "$WORK/figures.post.txt") reconciliation figures are identical before and after the restore (row counts, business totals, ledger, per-table content hashes, sequences)"
else
  fail "reconciliation figures differ between source and restored database:"; head -40 "$WORK/figures.diff"
fi
BAD_POST="$(awk -F'|' '$1 ~ /^invariant\./ && $2 != "0"' "$WORK/figures.post.txt")"
[ -z "$BAD_POST" ] && pass "all invariants hold on the restored database (referential integrity, constraints validated, sequences >= max(id), audit trigger present)" || { fail "restored invariants violated:"; echo "$BAD_POST"; }

# Schema-only dumps of both databases must be identical. Two benign, documented normalisations are applied to the TEXT only:
#   1. pg_dump 16.15 prints a random `\restrict <token>` line in every dump;
#   2. enum-style CHECK constraints and one partial-index predicate created by Laravel (`= ANY ((ARRAY[..])::text[])`) are deparsed
#      by PostgreSQL in an equivalent but textually different form after dump/restore (`= ANY (ARRAY[('..'::varchar)::text, ..])`);
#      those lines are compared by constraint/index name and allowed values. Every other line, including all other CHECK
#      constraints and index definitions, is compared verbatim.
normalize_schema() {
  grep -v -E '^.(un)?restrict [A-Za-z0-9]+$' "$1" | awk -v q="'" '
    /ARRAY\[/ && ((/CONSTRAINT/ && /CHECK/) || (/CREATE .*INDEX/ && / WHERE /)) {
      if (/CREATE .*INDEX/) { name = substr($0, 1, index($0, " WHERE ") - 1) }
      else { match($0, /CONSTRAINT [A-Za-z0-9_]+/); name = substr($0, RSTART, RLENGTH) }
      lits = ""; s = $0; re = q "[A-Za-z0-9_ -]*" q
      while (match(s, re)) { lits = lits substr(s, RSTART, RLENGTH) ","; s = substr(s, RSTART + RLENGTH) }
      print name " allowed-values " lits; next }
    { print }'
}
docker exec -e PGPASSWORD "$CONTAINER" pg_dump -U "$PG_USER" -s --no-owner --no-privileges "$SRC" > "$WORK/schema.src.sql"
docker exec -e PGPASSWORD "$CONTAINER" pg_dump -U "$PG_USER" -s --no-owner --no-privileges "$DST" > "$WORK/schema.dst.sql"
normalize_schema "$WORK/schema.src.sql" > "$WORK/schema.src.norm.sql"
normalize_schema "$WORK/schema.dst.sql" > "$WORK/schema.dst.norm.sql"
NORM_CHECKS="$(grep -c ' allowed-values ' "$WORK/schema.src.norm.sql" || true)"
if diff -u "$WORK/schema.src.norm.sql" "$WORK/schema.dst.norm.sql" > "$WORK/schema.diff"; then
  pass "schema-only dumps of source and restored database are identical ($(wc -l < "$WORK/schema.src.sql") lines: tables, constraints, indexes, sequences, triggers, functions; $NORM_CHECKS enum-style CHECK constraints / index predicates compared by name and allowed values)"
else fail "schema differs after restore"; head -30 "$WORK/schema.diff"; fi

# Audit immutability is enforced by the restored database itself (the trigger must refuse UPDATE and DELETE).
AUDIT_BEFORE="$(psql_c -d "$DST" -tAc 'select count(*) from audit_logs')"
if OUT="$(psql_c -d "$DST" -qc "UPDATE audit_logs SET result = 'tampered' WHERE id = (SELECT min(id) FROM audit_logs)" 2>&1)"; then fail "UPDATE on audit_logs was NOT refused"; else echo "$OUT" | grep -q "immutable" && pass "UPDATE on audit_logs refused by the restored trigger ($(echo "$OUT" | head -1 | sed 's/^ERROR: *//'))" || fail "UPDATE refused for an unexpected reason: $OUT"; fi
if OUT="$(psql_c -d "$DST" -qc "DELETE FROM audit_logs WHERE id = (SELECT min(id) FROM audit_logs)" 2>&1)"; then fail "DELETE on audit_logs was NOT refused"; else echo "$OUT" | grep -q "cannot be deleted" && pass "DELETE on audit_logs refused by the restored trigger ($(echo "$OUT" | head -1 | sed 's/^ERROR: *//'))" || fail "DELETE refused for an unexpected reason: $OUT"; fi
[ "$(psql_c -d "$DST" -tAc 'select count(*) from audit_logs')" = "$AUDIT_BEFORE" ] && pass "audit_logs row count unchanged after the refused statements ($AUDIT_BEFORE)" || fail "audit_logs changed"

# ------------------------------------------------------------------ 7. application smoke tests on the restored database
echo "== 7. application smoke tests on the restored database (php -S on a free 127.0.0.1 port)"
PORT="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0", $e, $m); echo explode(":", stream_socket_get_name($s, false))[1];')"
t10=$(ms)
# Each php -S request re-bootstraps the framework: use OPcache when the extension ships with this PHP (otherwise it is simply slower).
OPCACHE_FLAGS=()
if php -d zend_extension=php_opcache -d opcache.enable_cli=1 -r 'exit(extension_loaded("Zend OPcache") ? 0 : 1);' 2>/dev/null; then OPCACHE_FLAGS=(-d zend_extension=php_opcache -d opcache.enable_cli=1 -d opcache.memory_consumption=128); fi
echo "smoke server OPcache: $([ ${#OPCACHE_FLAGS[@]} -gt 0 ] && echo on || echo off)"
cd "$ROOT/apps/api/public"
DB_DATABASE="$DST" POS_WRITES_ENABLED=true php "${OPCACHE_FLAGS[@]}" -S "127.0.0.1:$PORT" index.php > "$WORK/server.log" 2>&1 &
SERVER_PID=$!
cd "$ROOT"
READY=0
for _ in $(seq 1 40); do
  [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$PORT/api/health" || true)" = "200" ] && { READY=1; break; }
  sleep 0.5
done
[ "$READY" = "1" ] || { fail "application did not answer /api/health on the restored database"; tail -5 "$WORK/server.log"; exit 1; }
echo "application serving the restored database on 127.0.0.1:$PORT (POS writes enabled for this server only)"
set +e
DB_DATABASE="$DST" SMOKE_BASE="http://127.0.0.1:$PORT/api" php "$DRILL/smoke-restored.php" | tee "$WORK/smoke.log"
SMOKE_RC=${PIPESTATUS[0]}
set -e
t11=$(ms)
stop_server
[ "$SMOKE_RC" = "0" ] && pass "read and write smoke tests passed ($(grep -c '^PASS' "$WORK/smoke.log") checks)" || fail "smoke tests failed ($(grep -c '^FAIL' "$WORK/smoke.log") failing check(s))"

# Invariants again after the application wrote into the restored database (new ids, ledger, payments, refunds, audit).
psql_in -d "$DST" -At -F'|' -f - < "$DRILL/reconcile.sql" > "$WORK/figures.post-writes.txt"
BAD_W="$(awk -F'|' '$1 ~ /^invariant\./ && $2 != "0"' "$WORK/figures.post-writes.txt")"
[ -z "$BAD_W" ] && pass "all invariants still hold after the write smoke tests (stock ledger, payments, refunds, sequences, audit)" || { fail "invariants violated after the write smoke tests:"; echo "$BAD_W"; }
echo "rows added by the write smoke tests: audit_logs $(( $(grep '^count.audit_logs|' "$WORK/figures.post-writes.txt" | cut -d'|' -f2) - $(grep '^count.audit_logs|' "$WORK/figures.post.txt" | cut -d'|' -f2) )), orders $(( $(grep '^count.orders|' "$WORK/figures.post-writes.txt" | cut -d'|' -f2) - $(grep '^count.orders|' "$WORK/figures.post.txt" | cut -d'|' -f2) )), stock_movements $(( $(grep '^count.stock_movements|' "$WORK/figures.post-writes.txt" | cut -d'|' -f2) - $(grep '^count.stock_movements|' "$WORK/figures.post.txt" | cut -d'|' -f2) ))"

# ------------------------------------------------------------------ summary
echo "== summary (MEASURED on a representative-but-small synthetic dataset on a Windows host with a tmpfs container; NOT an approved RTO, no RPO is claimed)"
echo "seed:                $(fmt_ms "$SEED_MS")"
echo "reconciliation:      $(fmt_ms "$RECON_MS") per run ($PRE_LINES figures)"
echo "pg_dump -Fc:         $(fmt_ms $((t2 - t1)))   ($DUMP_BYTES bytes; source database $SRC_DB_BYTES bytes)"
echo "AES-256 encrypt:     $(fmt_ms $((t3 - t2)))   ($ENC_BYTES bytes)"
echo "AES-256 decrypt:     $(fmt_ms $((t5 - t4)))"
echo "pg_restore:          $(fmt_ms $((t7 - t6)))   (restored database $DST_DB_BYTES bytes)"
echo "post-restore verify: $(fmt_ms $((t9 - t8))) reconciliation + schema diff + audit trigger tests"
echo "application smoke:   $(fmt_ms $((t11 - t10))) (server start, read + write tests)"
echo "restore path total (decrypt + restore + reconcile): $(fmt_ms $(( (t5 - t4) + (t7 - t6) + (t9 - t8) )))"
if [ "$FAILS" = "0" ]; then echo "== result: PASSED (every check passed)"; exit 0; else echo "== result: FAILED ($FAILS check(s) failed)"; exit 1; fi
