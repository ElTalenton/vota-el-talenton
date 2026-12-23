#!/bin/sh
set -eu
cd -P -- "$(dirname -- "$0")/.."

if [ -e .env ] || [ -L .env ] || [ -e .env.testing ] || [ -L .env.testing ] || [ -e bootstrap/cache/config.php ] || [ -L bootstrap/cache/config.php ]; then
    printf '%s\n' 'La suite requiere un checkout sin configuración ni caché de otro entorno.' >&2
    exit 1
fi

test_key=$(php -r 'echo base64_encode(random_bytes(32));')
exec env -i PATH="$PATH" APP_KEY="base64:$test_key" APP_ENV=testing APP_DEBUG=false VOTA_RELEVO_ISOLATED_TEST=1 \
    DB_CONNECTION=sqlite DB_DATABASE=:memory: MAIL_MAILER=array \
    VOTING_VERIFICATION_MAILER=verification VOTING_VERIFICATION_TRANSPORT=array \
    QUEUE_CONNECTION=sync CACHE_STORE=array SESSION_DRIVER=array php vendor/bin/pest "$@"
