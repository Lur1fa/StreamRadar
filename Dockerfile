# Base images are pinned by digest; Dependabot updates them.
FROM php:8.6-fpm@sha256:cc26e15a96c62e9851b836c8f4ebf275092f6c0ae7205b0b768dbb281396b7e7 AS base

# mbstring: the PHP 8.6 base image has none, and the Symfony polyfill covers only part of it.
# The compilers and headers of the base image are only needed to build the extensions.
RUN apt-get update \
    && apt-get install -y --no-install-recommends curl libonig5 nginx sqlite3 supervisor libonig-dev \
    && docker-php-ext-install bcmath pcntl mbstring \
    && apt-get purge -y --auto-remove libonig-dev $PHPIZE_DEPS \
    && rm -rf /var/lib/apt/lists/* \
    && php -m | grep -qx mbstring \
    && php -m | grep -qx pdo_sqlite

WORKDIR /app


# PHP dependencies
FROM base AS vendor

RUN apt-get update && apt-get install -y --no-install-recommends git unzip
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader

COPY . .
RUN composer dump-autoload --optimize


# Frontend assets
FROM node:22-trixie-slim@sha256:45721e27b64d8e502e2f73c1662ecc4ec1e21da6c750402cbff7b508b4e42298 AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
RUN npm run build


# The image itself: no compilers, Composer, Node.js or git
FROM base

COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=vendor /app/bootstrap/cache ./bootstrap/cache
COPY --from=assets /app/public/build ./public/build

# Create required directories
RUN mkdir -p storage/framework/sessions storage/framework/views storage/framework/cache storage/logs bootstrap/cache database

# nginx must have secure_link: the relay locations verify signatures with it
RUN nginx -V 2>&1 | grep -q http_secure_link_module

# Configure nginx (the site config is rendered again at container start)
RUN mkdir -p /var/cache/nginx/relay-img \
    && chown -R www-data:www-data /var/cache/nginx \
    && php artisan relay:render-nginx /app/docker/nginx.conf.template /etc/nginx/sites-available/default --resolver=127.0.0.11 \
    && nginx -t

# PHP-FPM pool sizing: the video relay and chat polls keep several workers busy
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-streamradar.conf

# Configure supervisor
COPY docker/supervisord.conf /etc/supervisor/conf.d/streampigeon.conf

# Set permissions
RUN chown -R www-data:www-data storage bootstrap/cache database

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# The volume at /app/database hides the migrations there, so the start script uses this copy
COPY database/migrations /app/migrations

# Release version shown in the UI (set by the publish workflow)
ARG APP_VERSION=dev
ENV APP_VERSION=$APP_VERSION

# Application log in `docker compose logs`, instead of a file that is lost with the container
ENV LOG_CHANNEL=stderr

EXPOSE 80

ENTRYPOINT ["/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/supervisord.conf"]
