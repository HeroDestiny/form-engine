#!/bin/sh
set -eu
mkdir -p /var/www/storage/app/private
test -w /var/www/storage/app/private
php artisan config:cache
php artisan route:cache
exec "$@"
