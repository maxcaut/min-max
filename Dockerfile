FROM php:8.5-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libonig-dev libzip-dev libxml2-dev unzip \
    && docker-php-ext-install pdo_pgsql mbstring zip dom \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-interaction --optimize-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x docker/entrypoint.sh
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr SESSION_DRIVER=cookie CACHE_STORE=file QUEUE_CONNECTION=sync DB_CONNECTION=pgsql PORT=10000
EXPOSE 10000
ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
