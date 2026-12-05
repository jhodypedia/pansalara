# syntax=docker/dockerfile:1.7

# ---------------------------------------------------------------------------
# laravel-core for development: PHP 8.3 CLI + extensions installed at build
# time, source bind-mounted at run time.
#
# Installing extensions on every container start (as a naive compose `command`
# would) recompiles pdo_pgsql and redis on each boot. Doing it here costs one
# build and keeps restarts fast.
# ---------------------------------------------------------------------------

FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev libzip-dev libicu-dev git unzip curl \
    && docker-php-ext-install -j"$(nproc)" pdo_pgsql zip intl bcmath pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

# Composer from the official image; no curl | php in a build step.
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Development PHP settings: show errors, no opcache (a stale cache during
# development is a confusing class of bug).
COPY infrastructure/docker/php-development.ini /usr/local/etc/php/conf.d/99-elena-dev.ini

WORKDIR /var/www/html

COPY services/laravel-core/composer.json services/laravel-core/composer.lock ./
RUN composer install --no-scripts --no-interaction --prefer-dist

COPY services/laravel-core ./
RUN composer dump-autoload --no-scripts

EXPOSE 8000

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
