#!/bin/sh
set -eu

port="${PORT:-10000}"

if [ "$port" != "10000" ]; then
    sed -i "s/Listen 10000/Listen ${port}/" /etc/apache2/ports.conf
    sed -i "s/<VirtualHost \\*:10000>/<VirtualHost *:${port}>/" \
        /etc/apache2/sites-available/000-default.conf
fi

if [ "${1:-}" = "apache2-foreground" ]; then
    for migration in \
        database/migrations/2026_11_12_000000_add_message_image_path.php \
        database/migrations/2026_11_16_000000_add_message_attachment_metadata.php \
        database/migrations/2026_11_17_000000_add_message_attachment_data.php \
        database/migrations/2026_11_18_000000_add_school_year_academic_records.php
    do
        echo "Running migration: $migration"
        if ! php artisan migrate --force --path="$migration"; then
            echo "WARNING: Migration failed ($migration). Continuing startup so the API can remain available." >&2
        fi
    done
fi

if [ -n "${TRACKED_INITIAL_ADMIN_NAME:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_EMAIL:-}" ] \
    || [ -n "${TRACKED_INITIAL_ADMIN_PASSWORD:-}" ]; then
    if ! php artisan db:seed --class=InitialAdminSeeder --force; then
        echo "WARNING: Initial admin seeding failed. Continuing startup." >&2
    fi
fi

exec "$@"
