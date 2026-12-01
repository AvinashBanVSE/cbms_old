#!/usr/bin/env bash

# Read-only preflight for the isolated AUTH-25 browser environments.
# Usage: check-auth25-runtime.sh <foundation|populated>

mode="${1:-}"
repo_root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
backend_url="${E2E_BACKEND_URL:-http://127.0.0.1:19000}"
frontend_url="${E2E_BASE_URL:-http://127.0.0.1:3001}"
expected_stage="setup_required"
required=(DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD AUTH25_BACKEND_PID AUTH25_FRONTEND_PID)
for name in "${required[@]}"; do
    if [[ -z "${!name:-}" ]]; then
        echo "runtime preflight: $name is required" >&2
        exit 2
    fi
done

if [[ "${CACHE_STORE:-}" != "database" ]]; then
    echo "runtime preflight: CACHE_STORE=database is required for connected security verification" >&2
    exit 1
fi
if [[ "${SESSION_DRIVER:-}" != "file" ]]; then
    echo "runtime preflight: SESSION_DRIVER=file is required for connected session verification" >&2
    exit 1
fi
if [[ "${MAIL_MAILER:-}" != "smtp" || -z "${MAIL_HOST:-}" || -z "${MAIL_PORT:-}" ]]; then
    echo "runtime preflight: SMTP transport settings are required" >&2
    exit 1
fi
for pid_name in AUTH25_BACKEND_PID AUTH25_FRONTEND_PID; do
    pid="${!pid_name}"
    if ! kill -0 "$pid" 2>/dev/null; then
        echo "runtime preflight: $pid_name=$pid is not running" >&2
        exit 1
    fi
    if [[ "$(readlink -f "/proc/$pid/cwd" 2>/dev/null)" != "$repo_root/backend" && "$pid_name" == AUTH25_BACKEND_PID ]]; then
        echo "runtime preflight: backend process is not owned by this worktree" >&2
        exit 1
    fi
    if [[ "$(readlink -f "/proc/$pid/cwd" 2>/dev/null)" != "$repo_root/frontend" && "$pid_name" == AUTH25_FRONTEND_PID ]]; then
        echo "runtime preflight: frontend process is not owned by this worktree" >&2
        exit 1
    fi
done
backend_env="$(tr '\0' '\n' <"/proc/${AUTH25_BACKEND_PID}/environ" 2>/dev/null)" || {
    echo "runtime preflight: cannot inspect backend process environment" >&2
    exit 1
}
for expected in "CACHE_STORE=database" "SESSION_DRIVER=file" "DB_DATABASE=$DB_DATABASE" "DB_HOST=$DB_HOST" "MAIL_MAILER=smtp"; do
    if ! grep -Fqx "$expected" <<<"$backend_env"; then
        echo "runtime preflight: backend effective environment missing $expected" >&2
        exit 1
    fi
done
frontend_env="$(tr '\0' '\n' <"/proc/${AUTH25_FRONTEND_PID}/environ" 2>/dev/null)" || {
    echo "runtime preflight: cannot inspect frontend process environment" >&2
    exit 1
}
if ! grep -Fqx "BACKEND_URL=$backend_url" <<<"$frontend_env"; then
    echo "runtime preflight: frontend BACKEND_URL does not match $backend_url" >&2
    exit 1
fi


if [[ "$mode" == "populated" ]]; then
    expected_stage="ready"
elif [[ "$mode" != "foundation" ]]; then
    echo "usage: $0 <foundation|populated>" >&2
    exit 2
fi

installation="$(curl --fail --silent --show-error "$backend_url/api/v1/installation")" || {
    echo "runtime preflight: backend unavailable at $backend_url" >&2
    exit 1
}
actual_stage="$(printf '%s' "$installation" | sed -n 's/.*"stage":"\([^"]*\)".*/\1/p')"
if [[ "$actual_stage" != "$expected_stage" ]]; then
    echo "runtime preflight: expected $expected_stage, received ${actual_stage:-unknown}" >&2
    exit 1
fi

curl --fail --silent --show-error --head "$frontend_url/pages/auth/login-v3" >/dev/null || {
    echo "runtime preflight: frontend unavailable at $frontend_url" >&2
    exit 1
}

if [[ -n "${DB_DATABASE:-}" && -n "${DB_HOST:-}" && -n "${DB_USERNAME:-}" ]]; then
    database="$(psql "host=$DB_HOST port=${DB_PORT:-5432} dbname=$DB_DATABASE user=$DB_USERNAME${DB_PASSWORD:+ password=$DB_PASSWORD}" -Atc 'select current_database()' 2>/dev/null)" || {
        echo "runtime preflight: PostgreSQL connection failed" >&2
        exit 1
    }
    if [[ "$database" != "$DB_DATABASE" ]]; then
        echo "runtime preflight: database identity mismatch" >&2
        exit 1
    fi
fi
cache_table="$(psql "host=$DB_HOST port=$DB_PORT dbname=$DB_DATABASE user=$DB_USERNAME password=$DB_PASSWORD" -Atc "select to_regclass('public.cache')" 2>/dev/null)" || {
    echo "runtime preflight: cache database query failed" >&2
    exit 1
}
if [[ "$cache_table" != "cache" ]]; then
    echo "runtime preflight: persistent cache table is unavailable" >&2
    exit 1
fi

echo "runtime preflight: $mode ready ($backend_url, $frontend_url${DB_DATABASE:+, database=$DB_DATABASE})"
