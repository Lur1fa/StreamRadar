FROM php:8.6-fpm AS base


RUN apt-get update && apt-get install -y \
    git unzip curl sqlite3 libsqlite3-dev libonig-dev nginx supervisor \
    && docker-php-ext-install pdo_sqlite bcmath pcntl mbstring \
    && rm -rf /var/lib/apt/lists/*

# The PHP 8.6 base image has no mbstring, and the Symfony polyfill covers only part of it
RUN php -m | grep -qx mbstring

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Install Node.js for asset building
RUN curl -fsSL https://deb.nodesource.com/setup_22.x | bash - \
    && apt-get install -y nodejs \
    && rm -rf /var/lib/apt/lists/*

# Copy composer files and install dependencies
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader

# Copy package files and install npm dependencies
COPY package.json package-lock.json ./
RUN npm ci

# Copy application code
COPY . .

# Complete composer autoload
RUN composer dump-autoload --optimize

# Build frontend assets
RUN npm run build && rm -rf node_modules

# Create required directories
RUN mkdir -p storage/framework/{sessions,views,cache} \
    && mkdir -p storage/logs \
    && mkdir -p bootstrap/cache \
    && mkdir -p database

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
