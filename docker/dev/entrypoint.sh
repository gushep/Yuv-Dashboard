#!/bin/sh
set -e
cd /var/www/html
mkdir -p storage/app/temp storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
composer install --no-interaction --prefer-dist --no-progress
php artisan config:clear
php artisan route:clear
php artisan event:clear
php artisan view:clear
chown -R www-data:www-data storage bootstrap/cache
exec "$@"
