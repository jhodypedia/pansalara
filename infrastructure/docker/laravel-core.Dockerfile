# syntax=docker/dockerfile:1.7

# ---------------------------------------------------------------------------
# laravel-core — PHP 8.3 FPM + nginx-free; served by php-fpm behind the proxy
# ---------------------------------------------------------------------------

FROM composer:2 AS vendor
WORKDIR /app
COPY services/laravel-core/composer.json services/laravel-core/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

COPY services/laravel-core ./
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# ---------------------------------------------------------------------------
FROM php:8.3-fpm-bookworm AS runtime

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
        unzip curl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql zip intl bcmath gd opcache pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/*

# Production PHP settings: no display of errors, real opcache.
COPY infrastructure/docker/php-production.ini /usr/local/etc/php/conf.d/99-elena.ini

WORKDIR /var/www/html
COPY --from=vendor /app /var/www/html

RUN groupadd --system --gid 10001 elena \
 && useradd --system --uid 10001 --gid elena --home /var/www/html elena \
 && chown -R elena:elena storage bootstrap/cache

USER elena
EXPOSE 9000

# FPM has no HTTP health endpoint of its own; the container health check asks
# php-fpm whether it is alive, and the API's /api/v1/health is checked by the
# proxy and by CI.
HEALTHCHECK --interval=20s --timeout=3s --start-period=15s --retries=3 \
  CMD php -r "exit(@fsockopen('127.0.0.1',9000)?0:1);"

CMD ["php-fpm", "-F"]
