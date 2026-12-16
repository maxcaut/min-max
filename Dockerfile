FROM php:8.5-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev unzip \
    && rm -rf /var/lib/apt/lists/*
# DOM and mbstring are already built into the official PHP image.
# Only compile the additional extensions needed by the application.
RUN docker-php-ext-install pdo_pgsql zip
RUN php -r 'foreach (["pdo_sqlite", "pdo_pgsql", "mbstring", "zip", "dom"] as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Missing PHP extension: ".$extension.PHP_EOL); exit(1); } }'
RUN a2enmod rewrite headers
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction --optimize-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize \
    && composer check-platform-reqs --no-dev \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x docker/entrypoint.sh
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr SESSION_DRIVER=cookie CACHE_STORE=file QUEUE_CONNECTION=sync DB_CONNECTION=sqlite PORT=10000
EXPOSE 10000
ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
