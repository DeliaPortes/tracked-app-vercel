#!/bin/sh
set -eu

port="${PORT:-10000}"

if [ "$port" != "10000" ]; then
    sed -i "s/Listen 10000/Listen ${port}/" /etc/apache2/ports.conf
    sed -i "s/<VirtualHost \\*:10000>/<VirtualHost *:${port}>/" \
        /etc/apache2/sites-available/000-default.conf
fi

if [ "${1:-}" = "apache2-foreground" ]; then
    php artisan migrate --force \
        --path=database/migrations/2026_11_12_000000_add_message_image_path.php
    php artisan migrate --force \
        --path=database/migrations/2026_11_16_000000_add_message_attachment_metadata.php
    php artisan migrate --force \
        --path=database/migrations/2026_11_17_000000_add_message_attachment_data.php
    php artisan migrate --force \
        --path=database/migrations/2026_11_18_000000_add_school_year_academic_records.php
fi

if [ -n "${TRACKED_INITIAL_ADMIN_NAME:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_EMAIL:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_PASSWORD:-}" ]; then
    php artisan db:seed --class=InitialAdminSeeder --force
fi

exec "$@"
