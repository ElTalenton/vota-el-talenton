#!/usr/bin/env bash
set -euo pipefail
umask 077

task6_mode="${1:---plan}"
task6_script_dir="$(cd "$(dirname "$0")" && pwd)"
task6_project_root="$(cd "$task6_script_dir/../.." && pwd)"
task6_config_cache_path="$task6_project_root/bootstrap/cache/config.php"

if [[ -e "$task6_config_cache_path" ]]; then
    echo 'Refusing local load: Laravel configuration cache must be absent.' >&2
    exit 64
fi

if [[ -n "${APP_CONFIG_CACHE:-}" ]]; then
    if [[ "$APP_CONFIG_CACHE" == /* ]]; then
        task6_config_cache_path="$APP_CONFIG_CACHE"
    else
        task6_config_cache_path="$task6_project_root/$APP_CONFIG_CACHE"
    fi

    if [[ -e "$task6_config_cache_path" ]]; then
        echo 'Refusing local load: Laravel configuration cache must be absent.' >&2
        exit 64
    fi
fi

unset APP_CONFIG_CACHE
export APP_CONFIG_CACHE=/dev/null/el-talenton-task6-config.php

# Never let inherited Laravel or libpq routing and credential state redirect
# this local peer/trust-only lifecycle, including its PHP/PDO children.
task6_inherited_database_variables=(
    DB_URL DB_PASSWORD
    PGDATABASE PGHOST PGHOSTADDR PGPORT PGUSER
    PGPASSWORD PGPASSFILE PGSERVICE PGSERVICEFILE PGSYSCONFDIR
    PGOPTIONS
    PGCHANNELBINDING PGREQUIREAUTH PGREQUIREPEER
    PGSSLCERT PGSSLKEY PGSSLROOTCERT PGSSLCRL PGSSLCRLDIR
    PGSSLMODE PGSSLNEGOTIATION PGSSLCERTMODE PGSSLSNI
    PGSSLMINPROTOCOLVERSION PGSSLMAXPROTOCOLVERSION
    PGREQUIRESSL PGSSLCOMPRESSION
    PGGSSENCMODE PGKRBSRVNAME PGGSSLIB PGGSSDELEGATION
    PGTARGETSESSIONATTRS PGLOADBALANCEHOSTS
)
unset "${task6_inherited_database_variables[@]}"

case "$task6_mode" in
    --plan)
        exec php "$task6_script_dir/sprint2-local-load.php"
        ;;
    --execute)
        ;;
    *)
        echo 'Usage: run-sprint2-local-load.sh [--plan|--execute]' >&2
        exit 64
        ;;
esac

for task6_command in php pg_isready createdb dropdb; do
    if ! command -v "$task6_command" >/dev/null 2>&1; then
        echo "Local load unavailable: required command $task6_command is missing." >&2
        exit 69
    fi
done

task6_pg_host=/tmp
task6_pg_port=5432
task6_pg_role="$(id -un)"
task6_suffix="$(date -u +%Y%m%dT%H%M%SZ)_$$_$(php -r 'echo bin2hex(random_bytes(4));')"
task6_database="el_talenton_task6_${task6_suffix}"
task6_created=0
task6_pg_config_file=''
task6_temp_directory="${TMPDIR:-/tmp}"
task6_temp_directory="${task6_temp_directory%/}"
task6_app_key="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
task6_identity_key="$(php -r 'echo bin2hex(random_bytes(32));')"
task6_pg_options='-c timezone=UTC -c statement_timeout=10000 -c lock_timeout=5000 -c idle_in_transaction_session_timeout=10000'

if [[ ! "$task6_database" =~ ^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$ ]]; then
    echo 'Refusing unsafe PostgreSQL database name.' >&2
    exit 64
fi

cleanup_task6_load_database() {
    local task6_original_status=$?
    trap - EXIT INT TERM HUP

    if [[ "$task6_created" -eq 1 ]]; then
        if [[ "$task6_database" =~ ^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$ ]]; then
            PGPASSFILE="$task6_pg_config_file" PGSERVICEFILE="$task6_pg_config_file" dropdb \
                --host="$task6_pg_host" \
                --port="$task6_pg_port" \
                --username="$task6_pg_role" \
                --no-password \
                --if-exists \
                --force \
                "$task6_database" >/dev/null || task6_original_status=1
            task6_created=0
        else
            echo 'Refusing cleanup: database name no longer matches the Task 6 prefix.' >&2
            task6_original_status=1
        fi
    fi

    if [[ -n "$task6_pg_config_file" ]]; then
        if [[ "$(dirname "$task6_pg_config_file")" == "$task6_temp_directory" ]] &&
            [[ "$(basename "$task6_pg_config_file")" =~ ^el-talenton-task6-pgconfig\.[A-Za-z0-9]+$ ]] &&
            [[ -f "$task6_pg_config_file" ]]; then
            rm -f -- "$task6_pg_config_file" || task6_original_status=1
            task6_pg_config_file=''
        else
            echo 'Refusing cleanup: PostgreSQL guard file is outside the task-owned temporary path.' >&2
            task6_original_status=1
        fi
    fi

    exit "$task6_original_status"
}
trap cleanup_task6_load_database EXIT INT TERM HUP

task6_pg_config_file="$(mktemp "$task6_temp_directory/el-talenton-task6-pgconfig.XXXXXX")"
chmod 0600 "$task6_pg_config_file"

PGPASSFILE="$task6_pg_config_file" PGSERVICEFILE="$task6_pg_config_file" \
    pg_isready --host="$task6_pg_host" --port="$task6_pg_port" >/dev/null

PGPASSFILE="$task6_pg_config_file" PGSERVICEFILE="$task6_pg_config_file" createdb \
    --host="$task6_pg_host" \
    --port="$task6_pg_port" \
    --username="$task6_pg_role" \
    --no-password \
    --template=template0 \
    "$task6_database"
task6_created=1

task6_environment=(
    APP_ENV=testing
    APP_DEBUG=false
    APP_KEY="$task6_app_key"
    DB_URL=
    DB_PASSWORD=
    DB_CONNECTION=pgsql
    DB_HOST="$task6_pg_host"
    DB_PORT="$task6_pg_port"
    DB_DATABASE="$task6_database"
    DB_USERNAME="$task6_pg_role"
    PGDATABASE="$task6_database"
    PGHOST="$task6_pg_host"
    PGHOSTADDR=
    PGPORT="$task6_pg_port"
    PGUSER="$task6_pg_role"
    PGPASSWORD=
    PGPASSFILE="$task6_pg_config_file"
    PGSERVICEFILE="$task6_pg_config_file"
    PGSSLMODE=disable
    PGOPTIONS="$task6_pg_options"
    CACHE_STORE=database
    CACHE_PREFIX="${task6_database}:"
    QUEUE_CONNECTION=sync
    SESSION_DRIVER=array
    MAIL_MAILER=array
    VOTING_IDENTITY_KEY="$task6_identity_key"
    VOTING_LOAD_CONFIRM=task6-disposable
)

cd "$task6_project_root"

env "${task6_environment[@]}" \
    php "$task6_script_dir/sprint2-local-load.php" --preflight >/dev/null

env "${task6_environment[@]}" \
    php artisan migrate --database=pgsql --force --no-interaction >/dev/null

env "${task6_environment[@]}" \
    php "$task6_script_dir/sprint2-local-load.php" --execute
