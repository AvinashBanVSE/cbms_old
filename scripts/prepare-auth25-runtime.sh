#!/usr/bin/env bash

set -euo pipefail

repo_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
backend="$repo_root/backend"
frontend="$repo_root/frontend"
runtime="$repo_root/.auth25-runtime"
mkdir -p "$runtime"

stage="${1:-populated}"
if [[ "$stage" != foundation && "$stage" != populated ]]; then
    echo "usage: $0 <foundation|populated>" >&2
    exit 2
fi

: "${DB_HOST:=127.0.0.1}"
: "${DB_PORT:=5432}"
: "${DB_DATABASE:=cbms_group_eb_fresh}"
: "${DB_USERNAME:=cbmstest}"
: "${DB_PASSWORD:=cbmstest}"
: "${APP_KEY:=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=}"
: "${MAIL_HOST:=127.0.0.1}"
: "${MAIL_PORT:=2525}"
: "${E2E_SETUP_SECRET:=auth25-e2e-secret-0123456789-abcdef}"
: "${BACKEND_PORT:=19000}"
: "${FRONTEND_PORT:=3001}"

export APP_ENV=testing APP_KEY DB_CONNECTION=pgsql DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
export CBM_SETUP_CODE_SHA256="$(printf '%s' "$E2E_SETUP_SECRET" | sha256sum | cut -d' ' -f1)"
export CACHE_STORE=database SESSION_DRIVER=file MAIL_MAILER=smtp MAIL_HOST MAIL_PORT
export MAIL_FROM_ADDRESS="${MAIL_FROM_ADDRESS:-hello@example.com}" MAIL_FROM_NAME="${MAIL_FROM_NAME:-CBMS}"
LOG_LEVEL="${LOG_LEVEL:-debug}"
export LOG_LEVEL="${LOG_LEVEL,,}" LOG_JSON="${LOG_JSON:-false}" BCRYPT_ROUNDS="${BCRYPT_ROUNDS:-4}"
export E2E_BACKEND_URL="http://127.0.0.1:$BACKEND_PORT" E2E_BASE_URL="http://127.0.0.1:$FRONTEND_PORT"

if [[ "$(psql "host=$DB_HOST port=$DB_PORT dbname=$DB_DATABASE user=$DB_USERNAME password=$DB_PASSWORD" -Atc 'select current_database()')" != "$DB_DATABASE" ]]; then
    echo "runtime: database identity mismatch" >&2
    exit 1
fi
if [[ "$(psql "host=$DB_HOST port=$DB_PORT dbname=$DB_DATABASE user=$DB_USERNAME password=$DB_PASSWORD" -Atc "select to_regclass('public.cache')")" != "cache" ]]; then
    echo "runtime: persistent cache table unavailable" >&2
    exit 1
fi
expected_stage=setup_required
[[ "$stage" == populated ]] && expected_stage=ready

for name in backend frontend; do
    pid_file="$runtime/$name.pid"
    expected="$backend"
    [[ "$name" == frontend ]] && expected="$frontend"
    if [[ -f "$pid_file" ]]; then
        pid="$(cat "$pid_file")"
        if [[ -r "/proc/$pid/cwd" && "$(readlink -f "/proc/$pid/cwd")" == "$expected" ]]; then
            kill "$pid" 2>/dev/null || true
        fi
    fi
    while read -r pid command; do
        [[ -n "$pid" ]] || continue
        cwd="$(readlink -f "/proc/$pid/cwd" 2>/dev/null || true)"
        [[ "$cwd" == "$expected" ]] || continue
        if [[ "$name" == backend && "$command" == *"php -S 127.0.0.1:$BACKEND_PORT"* ]] || [[ "$name" == frontend && "$command" == *"next dev --hostname 127.0.0.1 --port $FRONTEND_PORT"* ]]; then
            kill "$pid" 2>/dev/null || true
        fi
    done < <(ps -eo pid=,args=)
done
sleep 1

(
    cd "$backend"
    exec php -S "127.0.0.1:$BACKEND_PORT" -t public
) >"$runtime/backend.log" 2>&1 &
backend_pid=$!
echo "$backend_pid" >"$runtime/backend.pid"

(
    cd "$frontend"
    exec env BACKEND_URL="$E2E_BACKEND_URL" "$frontend/node_modules/.bin/next" dev --hostname 127.0.0.1 --port "$FRONTEND_PORT"
) >"$runtime/frontend.log" 2>&1 &
frontend_pid=$!
echo "$frontend_pid" >"$runtime/frontend.pid"

ready=false
for _ in {1..120}; do
    if curl --fail --silent "$E2E_BACKEND_URL/api/v1/installation" >/dev/null && curl --fail --silent --head "$E2E_BASE_URL/pages/auth/login-v3" >/dev/null; then
        ready=true
        break
    fi
    sleep 1
done
if [[ "$ready" != true ]]; then
    echo "runtime: services did not become reachable" >&2
    exit 1
fi
actual_stage="$(curl --fail --silent "$E2E_BACKEND_URL/api/v1/installation" | sed -n 's/.*"stage":"\([^"]*\)".*/\1/p')"
if [[ "$actual_stage" != "$expected_stage" ]]; then
    echo "runtime: expected $expected_stage, received ${actual_stage:-unknown}" >&2
    exit 1
fi

export AUTH25_BACKEND_PID="$backend_pid" AUTH25_FRONTEND_PID="$frontend_pid"
export MAIL_MAILER MAIL_HOST MAIL_PORT CACHE_STORE SESSION_DRIVER
bash "$repo_root/scripts/check-auth25-runtime.sh" "$stage"
cat <<EOF
runtime prepared: stage=$stage backend_pid=$backend_pid frontend_pid=$frontend_pid database=$DB_DATABASE smtp=$MAIL_HOST:$MAIL_PORT
EOF
