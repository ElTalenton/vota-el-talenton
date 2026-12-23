#!/usr/bin/env bash
set -euo pipefail
umask 077

if [[ "$#" -ne 0 ]]; then
    echo 'Usage: run-gate.sh' >&2
    exit 64
fi

task6_script_dir="$(cd "$(dirname "$0")" && pwd)"
task6_project_root="$(cd "$task6_script_dir/../../.." && pwd)"
task6_config_cache_path="$task6_project_root/bootstrap/cache/config.php"

if [[ -e "$task6_config_cache_path" ]]; then
    echo 'Refusing PostgreSQL Gate: Laravel configuration cache must be absent.' >&2
    exit 64
fi

if [[ -n "${APP_CONFIG_CACHE:-}" ]]; then
    if [[ "$APP_CONFIG_CACHE" == /* ]]; then
        task6_config_cache_path="$APP_CONFIG_CACHE"
    else
        task6_config_cache_path="$task6_project_root/$APP_CONFIG_CACHE"
    fi

    if [[ -e "$task6_config_cache_path" ]]; then
        echo 'Refusing PostgreSQL Gate: Laravel configuration cache must be absent.' >&2
        exit 64
    fi
fi

unset APP_CONFIG_CACHE
export APP_CONFIG_CACHE=/dev/null/el-talenton-task6-config.php

# Never let application or libpq credentials inherited from a shell influence
# this local peer/trust-only gate.
unset DB_URL DB_PASSWORD PGPASSWORD PGPASSFILE
unset PGDATABASE PGHOST PGHOSTADDR PGPORT PGUSER PGSERVICE PGSERVICEFILE PGSSLMODE

for task6_command in php pg_isready createdb dropdb psql; do
    if ! command -v "$task6_command" >/dev/null 2>&1; then
        echo "PostgreSQL Gate unavailable: required local command $task6_command is missing." >&2
        exit 69
    fi
done

if ! php -r 'exit(extension_loaded("pdo_pgsql") ? 0 : 1);'; then
    echo 'PostgreSQL Gate unavailable: PHP pdo_pgsql is required.' >&2
    exit 69
fi

task6_pg_host=/tmp
task6_pg_port=5432
task6_pg_role="$(id -un)"
task6_suffix="$(date -u +%Y%m%dT%H%M%SZ)_$$_$(php -r 'echo bin2hex(random_bytes(4));')"
task6_database="el_talenton_task6_${task6_suffix}"
task6_database_guard="$task6_database"
task6_created=0
task6_app_key="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
task6_identity_key="$(php -r 'echo bin2hex(random_bytes(32));')"
task6_pg_options='-c timezone=UTC -c statement_timeout=10000 -c lock_timeout=5000 -c idle_in_transaction_session_timeout=10000'
task6_pg_config_file=''
task6_temp_directory="${TMPDIR:-/tmp}"
task6_temp_directory="${task6_temp_directory%/}"

if [[ ! "$task6_pg_role" =~ ^[A-Za-z_][A-Za-z0-9_.-]*$ ]]; then
    echo 'Refusing PostgreSQL Gate: unsafe local role name.' >&2
    exit 64
fi

if [[ ! "$task6_database" =~ ^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$ ]]; then
    echo 'Refusing PostgreSQL Gate: unsafe disposable database name.' >&2
    exit 64
fi

task6_psql() {
    PGPASSFILE="$task6_pg_config_file" \
        PGSERVICEFILE="$task6_pg_config_file" \
        PGOPTIONS="$task6_pg_options" \
        psql \
        --host="$task6_pg_host" \
        --port="$task6_pg_port" \
        --username="$task6_pg_role" \
        --no-password \
        --set=ON_ERROR_STOP=1 \
        "$@"
}

cleanup_task6_gate_database() {
    local task6_original_status=$?
    local task6_cleanup_status=0
    local task6_database_exists=''
    trap - EXIT INT TERM HUP

    if [[ "$task6_created" -eq 1 ]]; then
        if [[ "$task6_database" != "$task6_database_guard" ]] ||
            [[ ! "$task6_database" =~ ^el_talenton_task6_[0-9]{8}T[0-9]{6}Z_[0-9]+_[0-9a-f]{8}$ ]]; then
            echo 'Refusing PostgreSQL Gate cleanup: disposable database identity changed.' >&2
            task6_cleanup_status=1
        else
            if ! task6_psql \
                --dbname=postgres \
                --tuples-only \
                --no-align \
                --command="select pg_terminate_backend(pid) from pg_stat_activity where datname = '$task6_database' and pid <> pg_backend_pid();" \
                >/dev/null; then
                echo 'PostgreSQL Gate cleanup could not terminate actors for its disposable database.' >&2
                task6_cleanup_status=1
            fi

            if ! PGPASSFILE="$task6_pg_config_file" \
                PGSERVICEFILE="$task6_pg_config_file" \
                PGOPTIONS="$task6_pg_options" \
                dropdb \
                --host="$task6_pg_host" \
                --port="$task6_pg_port" \
                --username="$task6_pg_role" \
                --no-password \
                --if-exists \
                --force \
                "$task6_database" >/dev/null; then
                echo 'PostgreSQL Gate cleanup could not drop its disposable database.' >&2
                task6_cleanup_status=1
            fi

            if ! task6_database_exists="$(task6_psql \
                --dbname=postgres \
                --tuples-only \
                --no-align \
                --command="select exists (select 1 from pg_database where datname = '$task6_database');")"; then
                echo 'PostgreSQL Gate cleanup could not verify its disposable database.' >&2
                task6_cleanup_status=1
            elif [[ "$task6_database_exists" != 'f' ]]; then
                echo 'PostgreSQL Gate cleanup verification found its disposable database still present.' >&2
                task6_cleanup_status=1
            else
                printf 'PostgreSQL Gate cleanup verified for its disposable database.\n'
                task6_created=0
            fi
        fi
    fi

    if [[ -n "$task6_pg_config_file" ]]; then
        if [[ "$(dirname "$task6_pg_config_file")" == "$task6_temp_directory" ]] &&
            [[ "$(basename "$task6_pg_config_file")" =~ ^el-talenton-task6-pgconfig\.[A-Za-z0-9]+$ ]] &&
            [[ -f "$task6_pg_config_file" ]]; then
            rm -f -- "$task6_pg_config_file" || task6_cleanup_status=1
            task6_pg_config_file=''
        else
            echo 'Refusing PostgreSQL Gate cleanup: PostgreSQL guard file is outside the task-owned temporary path.' >&2
            task6_cleanup_status=1
        fi
    fi

    if [[ "$task6_original_status" -ne 0 ]]; then
        exit "$task6_original_status"
    fi

    exit "$task6_cleanup_status"
}

trap cleanup_task6_gate_database EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

task6_pg_config_file="$(mktemp "$task6_temp_directory/el-talenton-task6-pgconfig.XXXXXX")"
chmod 0600 "$task6_pg_config_file"

task6_environment=(
    APP_ENV=testing
    APP_DEBUG=false
    APP_KEY="$task6_app_key"
    DB_URL=
    DB_PASSWORD=
    PGPASSWORD=
    PGPASSFILE="$task6_pg_config_file"
    PGSERVICEFILE="$task6_pg_config_file"
    LOG_CHANNEL=null
    DB_CONNECTION=pgsql
    DB_HOST="$task6_pg_host"
    DB_PORT="$task6_pg_port"
    DB_DATABASE="$task6_database"
    DB_USERNAME="$task6_pg_role"
    DB_SSLMODE=disable
    CACHE_STORE=database
    CACHE_PREFIX="${task6_database}:"
    QUEUE_CONNECTION=sync
    SESSION_DRIVER=array
    MAIL_MAILER=array
    VOTING_IDENTITY_KEY="$task6_identity_key"
    VOTING_TEST_PG_DATABASE="$task6_database"
    PGOPTIONS="$task6_pg_options"
)

if ! PGPASSFILE="$task6_pg_config_file" PGSERVICEFILE="$task6_pg_config_file" \
    pg_isready --host="$task6_pg_host" --port="$task6_pg_port" >/dev/null; then
    echo 'PostgreSQL Gate unavailable on the local /tmp:5432 socket.' >&2
    exit 69
fi

# A signal cannot land between a successful create and arming cleanup. A
# collision still fails without ever marking (or dropping) a pre-existing DB.
trap '' INT TERM HUP
if PGPASSFILE="$task6_pg_config_file" \
    PGSERVICEFILE="$task6_pg_config_file" \
    PGOPTIONS="$task6_pg_options" \
    createdb \
    --host="$task6_pg_host" \
    --port="$task6_pg_port" \
    --username="$task6_pg_role" \
    --no-password \
    --template=template0 \
    "$task6_database"; then
    task6_created=1
else
    trap 'exit 130' INT
    trap 'exit 143' TERM
    trap 'exit 129' HUP
    echo 'PostgreSQL Gate could not create its disposable database.' >&2
    exit 70
fi
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

task6_current_database="$(task6_psql \
    --dbname="$task6_database" \
    --tuples-only \
    --no-align \
    --command='select current_database();')"

if [[ "$task6_current_database" != "$task6_database" ]]; then
    echo 'Refusing PostgreSQL Gate: connected database does not match the disposable target.' >&2
    exit 70
fi

task6_server_version="$(task6_psql \
    --dbname="$task6_database" \
    --tuples-only \
    --no-align \
    --command='show server_version;')"
printf 'PostgreSQL Gate server version: %s\n' "$task6_server_version"

cd "$task6_project_root"

env "${task6_environment[@]}" \
    php artisan migrate --database=pgsql --force --no-interaction >/dev/null

env "${task6_environment[@]}" \
    php artisan test \
        tests/Integration/Postgres/PostgresGateSchemaTest.php \
        tests/Integration/Postgres/RegistrationGateTest.php \
        tests/Feature/Voting/VerificationPostgresConcurrencyTest.php \
        tests/Feature/Voting/VotePostgresConcurrencyTest.php \
        tests/Feature/Voting/PopularVoteResultPostgresConcurrencyTest.php \
        tests/Feature/Voting/FinalEventResultTest.php \
        --colors=never
