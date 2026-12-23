#!/bin/sh
set -eu

# Every container builds its own config/route/view cache on start, instead
# of relying on a shared volume or a manual post-deploy step against
# whichever container happens to be "current". This makes every replica
# self-contained: nothing to race with another replica over, and nothing
# that a rolling deploy can leave half-warmed.
php artisan config:clear >/dev/null
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec "$@"
