#!/bin/sh
set -eu
: "${PORT:=10000}"
: "${APP_KEY:?Impostare APP_KEY nelle variabili ambiente Render}"
export DB_CONNECTION="${DB_CONNECTION:-sqlite}"
case "$DB_CONNECTION" in
    sqlite)
        # Ignore an old PostgreSQL URL when SQLite is explicitly selected.
        unset DB_URL
        export DB_DATABASE="${DB_DATABASE:-/var/www/html/storage/app/min-max.sqlite}"
        mkdir -p "$(dirname "$DB_DATABASE")"
        if [ ! -f "$DB_DATABASE" ]; then
            touch "$DB_DATABASE"
        fi
        chown www-data:www-data "$(dirname "$DB_DATABASE")" "$DB_DATABASE"
        chmod 775 "$(dirname "$DB_DATABASE")"
        chmod 664 "$DB_DATABASE"
        ;;
    pgsql)
        : "${DB_URL:?Impostare DB_URL con la connessione PostgreSQL esterna}"
        ;;
    *)
        echo "DB_CONNECTION non supportata: usare sqlite o pgsql." >&2
        exit 1
        ;;
esac
sed -i "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/\*:80/*:${PORT}/" /etc/apache2/sites-available/000-default.conf
php artisan config:cache
php artisan view:cache
php artisan migrate --force
# Migrations run as root; Apache must also be able to write WAL/journal files.
if [ "$DB_CONNECTION" = "sqlite" ]; then
    chown -R www-data:www-data "$(dirname "$DB_DATABASE")"
fi
exec apache2-foreground
