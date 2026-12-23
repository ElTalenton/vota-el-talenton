#!/bin/sh
set -eu

cd -P -- "$(dirname -- "$0")/.."
umask 077

if [ -e .env ] || [ -L .env ] || [ -e .env.local ] || [ -L .env.local ] || [ -e bootstrap/cache/config.php ] || [ -L bootstrap/cache/config.php ] || [ -e public/hot ] || [ -L public/hot ]; then
    printf '%s\n' 'La demo requiere un checkout sin configuración ni caché de otro entorno.' >&2
    exit 1
fi

if [ ! -f vendor/autoload.php ] || [ ! -f public/build/manifest.json ]; then
    printf '%s\n' 'Instala las dependencias y compila el frontend según el README.' >&2
    exit 1
fi

if [ -L .demo ] || { [ -e .demo ] && [ ! -d .demo ]; }; then
    printf '%s\n' 'La ruta .demo debe ser un directorio local, no un enlace.' >&2
    exit 1
fi
mkdir -p .demo
demo_dir=$(mktemp -d "$PWD/.demo/run.XXXXXX")
demo_db="$demo_dir/vota-demo.sqlite"
touch "$demo_db"

demo_php() {
    env -i PATH="$PATH" HOME="$demo_dir" APP_ENV=local APP_DEBUG=false APP_URL=http://127.0.0.1:4191 \
        APP_KEY="base64:$demo_key" VOTING_IDENTITY_KEY="$demo_identity_key" \
        APP_MAINTENANCE_DRIVER=file LOG_CHANNEL=stderr CACHE_STORE=array \
        DB_CONNECTION=sqlite DB_DATABASE="$demo_db" QUEUE_CONNECTION=sync SESSION_DRIVER=file \
        MAIL_MAILER=array VOTING_VERIFICATION_MAILER=verification VOTING_VERIFICATION_TRANSPORT=array \
        VOTA_RELEVO_DEMO=true php "$@"
}

demo_key=$(php -r 'echo base64_encode(random_bytes(32));')
demo_identity_key=$(php -r 'echo bin2hex(random_bytes(32));')
demo_php scripts/prepare-demo.php

if [ "$(readlink public/storage 2>/dev/null || true)" != ../storage/app/public ]; then
    if [ -e public/storage ] || [ -L public/storage ]; then
        printf '%s\n' 'public/storage existe y no es el enlace esperado; no se modificó.' >&2
        exit 1
    fi
    ln -s ../storage/app/public public/storage
fi

if [ "${1:-}" = '--prepare-only' ]; then
    exit 0
fi
demo_php artisan serve --host=127.0.0.1 --port=4191 --tries=1 --no-reload
