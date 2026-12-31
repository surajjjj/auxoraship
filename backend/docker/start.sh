#!/bin/sh
# Settings come from the environment, so they are cached when the container starts, not when the image is built.
set -e
php artisan config:cache >/dev/null
php artisan route:cache >/dev/null
php artisan event:cache >/dev/null
exec "$@"
