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
        --path=database/migrations/2026_11_03_000000_create_password_reset_verification_codes.php
    php artisan migrate --force \
        --path=database/migrations/2026_11_13_000000_add_message_attachment_metadata.php
    php artisan migrate --force \
        --path=database/migrations/2026_11_15_000000_add_user_notifications_and_final_observations.php
fi

if [ -n "${TRACKED_INITIAL_ADMIN_NAME:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_EMAIL:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_PASSWORD:-}" ]; then
    php artisan db:seed --class=InitialAdminSeeder --force
fi

exec "$@"
