#!/bin/sh
set -eu
: "${PORT:=10000}"
: "${APP_KEY:?Impostare APP_KEY nelle variabili ambiente Render}"
: "${DB_URL:?Impostare DB_URL con la connessione PostgreSQL esterna}"
sed -i "s/Listen 80/Listen ${PORT}/" /etc/apache2/ports.conf
sed -i "s/\*:80/*:${PORT}/" /etc/apache2/sites-available/000-default.conf
php artisan config:cache
php artisan view:cache
php artisan migrate --force
exec apache2-foreground
