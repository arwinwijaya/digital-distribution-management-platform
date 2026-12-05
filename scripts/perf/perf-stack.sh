#!/usr/bin/env bash
# Isolated production-like performance stack (docker compose project `ddpperf`) - lifecycle helper.
#
#   perf-stack.sh init            generate stack.env (throw-away secrets, never printed), nginx.conf and the override files in $PERF_DIR
#   perf-stack.sh build           build the API image from the working tree (tag ddpperf-api:local; layers are cached, nothing else is touched)
#   perf-stack.sh up              start db + redis, create the isolated database, start api (migrations) + nginx
#   perf-stack.sh seed [scale]    base seeders + POS seller in the api container, business data through the real app (drill seeder), load users
#   perf-stack.sh set KEY=VALUE   change a non-secret setting in stack.env (PERF_RATE_GENERAL, PERF_FPM_MAX_CHILDREN, PERF_OPCACHE ...)
#   perf-stack.sh apply           regenerate the override files from stack.env and recreate ONLY the api container
#   perf-stack.sh psql [args]     psql inside the perf db container (database = the isolated one)
#   perf-stack.sh down            remove containers, network and volumes of project ddpperf, then verify nothing is left
#
# SAFETY: every docker command is scoped to the compose project `ddpperf` / container names ddpperf-*. The development stack
# (digital-distribution-management-platform-*, port 8080) and ddp-pgtest are never referenced. Host ports bind to 127.0.0.1.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
[ -n "${PERF_DIR:-}" ] || { echo "set PERF_DIR to a directory OUTSIDE the repository (stack.env with secrets and raw results live there)"; exit 2; }
mkdir -p "$PERF_DIR"
PERF_DIR="$(cygpath -m -l "$PERF_DIR" 2>/dev/null || echo "$PERF_DIR")"
ENVF="$PERF_DIR/stack.env"
DC() { docker compose -p ddpperf -f "$ROOT/scripts/perf/compose.perf.yml" --env-file "$ENVF" "$@"; }
getv() { grep -E "^$1=" "$ENVF" | head -1 | cut -d= -f2-; }
free_port() { node -e 'const s=require("net").createServer().listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})'; }

gen_overrides() {
  local opc mc
  opc="$(getv PERF_OPCACHE)"; mc="$(getv PERF_FPM_MAX_CHILDREN)"
  {
    echo "; own-stack override file (generated)"
    [ "$opc" = "off" ] && echo "opcache.enable=0"
  } > "$PERF_DIR/php-extra.ini"
  {
    echo "[www]"
    echo "pm.status_path = /fpm-status"
    [ -n "$mc" ] && { echo "pm.max_children = $mc"; echo "pm.start_servers = $mc"; echo "pm.min_spare_servers = $mc"; echo "pm.max_spare_servers = $mc"; }
    true
  } > "$PERF_DIR/fpm-extra.conf"
  cp -f "$ROOT/scripts/perf/opcache-status.php" "$PERF_DIR/opcache-status.php"
  PERF_ROOT_JS="$ROOT" PERF_DIR_JS="$PERF_DIR" node -e '
    const fs=require("fs");
    let c=fs.readFileSync(process.env.PERF_ROOT_JS+"/docker/nginx/default.conf","utf8");
    c=c.replace(/upstream nextjs \{[^}]*\}\s*/,"");
    // replace the Next.js catch-all location with a 404 (no web service in this stack)
    c=c.replace(/location \/ \{[\s\S]*?proxy_read_timeout 60s;\s*\}/,"location / { return 404; }");
    const status=`
    # perf-stack only: status endpoints (reachable on 127.0.0.1 only)
    location = /fpm-status {
        include fastcgi_params;
        fastcgi_pass api:9000;
        fastcgi_param SCRIPT_FILENAME /fpm-status;
        fastcgi_param SCRIPT_NAME /fpm-status;
    }
    location = /opcache-status {
        include fastcgi_params;
        fastcgi_pass api:9000;
        fastcgi_param SCRIPT_FILENAME /opt/perf/opcache-status.php;
        fastcgi_param SCRIPT_NAME /opcache-status.php;
    }
    location = /nginx-status { stub_status; }
`;
    c=c.replace("    # ── Laravel API (php-fpm)", status+"\n    # ── Laravel API (php-fpm)");
    fs.writeFileSync(process.env.PERF_DIR_JS+"/nginx.conf",c);
  '
}

cmd="${1:-}"; shift || true
case "$cmd" in
  init)
    mkdir -p "$PERF_DIR/results"
    if [ ! -f "$ENVF" ]; then
      HEX="$(od -An -N4 -tx1 /dev/urandom | tr -d ' \n')"
      umask 077
      {
        echo "PERF_DIR=$PERF_DIR"
        echo "PERF_ROOT=$ROOT"
        echo "PERF_API_IMAGE=ddpperf-api:local"
        echo "PERF_DB_NAME=ddp_bizdrill_$HEX"
        echo "PERF_DB_PORT=$(free_port)"
        echo "PERF_NGINX_PORT=$(free_port)"
        echo "PERF_DB_PASSWORD=$(openssl rand -hex 16)"
        echo "PERF_APP_KEY=base64:$(openssl rand -base64 32)"
        echo "PERF_JWT_SECRET=$(openssl rand -hex 32)"
        echo "PERF_RATE_GENERAL=100000"
        echo "PERF_RATE_LOOKUP="; echo "PERF_RATE_REPORT="; echo "PERF_RATE_POS_CHECKOUT="; echo "PERF_RATE_PAYMENT_VERIFY="; echo "PERF_RATE_PAYMENT_REVERSE="
        echo "PERF_OPCACHE=on"
        echo "PERF_FPM_MAX_CHILDREN="
        echo "PERF_PG_LOG_MIN_MS=1000"
      } > "$ENVF"
    fi
    gen_overrides
    echo "initialised $PERF_DIR (db name $(getv PERF_DB_NAME), nginx 127.0.0.1:$(getv PERF_NGINX_PORT), db 127.0.0.1:$(getv PERF_DB_PORT))"
    ;;
  build)
    ( cd "$ROOT" && docker build -f apps/api/Dockerfile --target app -t "$(getv PERF_API_IMAGE)" . )
    ;;
  up)
    DC up -d db redis
    for _ in $(seq 1 40); do [ "$(docker inspect -f '{{.State.Health.Status}}' ddpperf-db 2>/dev/null)" = healthy ] && break; sleep 2; done
    DB="$(getv PERF_DB_NAME)"
    docker exec -e PGPASSWORD="$(getv PERF_DB_PASSWORD)" ddpperf-db psql -U ddp_user -d postgres -qc "CREATE DATABASE \"$DB\"" || true
    docker exec -e PGPASSWORD="$(getv PERF_DB_PASSWORD)" ddpperf-db psql -U ddp_user -d "$DB" -qc "CREATE EXTENSION IF NOT EXISTS pg_stat_statements"
    DC up -d api nginx
    for _ in $(seq 1 60); do [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$(getv PERF_NGINX_PORT)/api/health" || true)" = 200 ] && { echo "api healthy"; exit 0; }; sleep 2; done
    echo "api did not become healthy"; DC logs --tail 30 api; exit 1
    ;;
  seed)
    SCALE="${1:-6}"
    DB="$(getv PERF_DB_NAME)"
    docker exec ddpperf-api php artisan db:seed --class=DatabaseSeeder --force --no-interaction >/dev/null
    docker exec ddpperf-api php artisan pos:provision-seller --no-interaction >/dev/null
    export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$(getv PERF_DB_PORT)" DB_DATABASE="$DB" DB_USERNAME=ddp_user DB_PASSWORD="$(getv PERF_DB_PASSWORD)"
    export APP_KEY="$(getv PERF_APP_KEY)" JWT_SECRET="$(getv PERF_JWT_SECRET)"
    export APP_DEBUG=false CACHE_STORE=array QUEUE_CONNECTION=sync MAIL_MAILER=array SESSION_DRIVER=array LOG_CHANNEL=stderr
    export TELESCOPE_ENABLED=false WHATSAPP_ENABLED=false
    echo "seeding at scale $SCALE (this can take a while)"
    BCRYPT_ROUNDS=4 DRILL_WORKERS="${DRILL_WORKERS:-6}" php -d memory_limit=2G "$ROOT/scripts/drill/seed-business-data.php" --scale="$SCALE" --summary="$PERF_DIR/results/seed-summary.json"
    php "$ROOT/scripts/perf/setup-load-users.php"
    ;;
  set)
    for kv in "$@"; do
      k="${kv%%=*}"; v="${kv#*=}"
      case "$k" in PERF_RATE_*|PERF_OPCACHE|PERF_FPM_MAX_CHILDREN|PERF_PG_LOG_MIN_MS|PERF_API_CPUS|PERF_DB_CPUS) ;; *) echo "refusing to set $k"; exit 2 ;; esac
      if grep -qE "^$k=" "$ENVF"; then sed -i "s|^$k=.*|$k=$v|" "$ENVF"; else echo "$k=$v" >> "$ENVF"; fi
    done
    ;;
  apply)
    gen_overrides
    DC up -d --force-recreate --no-deps api
    for _ in $(seq 1 60); do [ "$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$(getv PERF_NGINX_PORT)/api/health" || true)" = 200 ] && { echo "api healthy"; exit 0; }; sleep 2; done
    echo "api did not become healthy"; exit 1
    ;;
  psql)
    docker exec -i -e PGPASSWORD="$(getv PERF_DB_PASSWORD)" ddpperf-db psql -U ddp_user -d "$(getv PERF_DB_NAME)" "$@"
    ;;
  down)
    DC down -v --remove-orphans || true
    docker rm -f ddpperf-api ddpperf-nginx ddpperf-redis ddpperf-db >/dev/null 2>&1 || true
    echo "remaining containers named ddpperf*: $(docker ps -a --filter name=ddpperf -q | wc -l)"
    echo "remaining volumes ddpperf*:         $(docker volume ls -q --filter name=ddpperf | wc -l)"
    echo "remaining networks ddpperf*:        $(docker network ls -q --filter name=ddpperf | wc -l)"
    ;;
  *) sed -n 2,14p "$0"; exit 2 ;;
esac
