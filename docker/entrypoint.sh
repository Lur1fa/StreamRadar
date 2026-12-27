#!/bin/sh
set -e

# Create .env from .env.example if missing
if [ ! -f /app/.env ]; then
    cp /app/.env.example /app/.env
fi

# APP_KEY encrypts the stored secrets and must come from the .env next to
# docker-compose.yml. It is never generated here: a key that only lives in the
# container is lost on the next update, and every stored secret with it.
if [ -z "$APP_KEY" ] && ! grep -q "^APP_KEY=." /app/.env 2>/dev/null; then
    echo "" >&2
    echo "  ERROR: APP_KEY is not set. Add it to the .env next to docker-compose.yml:" >&2
    echo '    echo "APP_KEY=base64:$(openssl rand -base64 32)" >> .env' >&2
    echo "  then run: docker compose up -d" >&2
    echo "" >&2
    exit 1
fi

# Render the nginx site config: the relay secret, DNS server and chat port are only known now.
# Stops the start if DNS_RESOLVER or REVERB_SERVER_PORT can't work.
php /app/artisan relay:render-nginx /app/docker/nginx.conf.template /etc/nginx/sites-available/default

# Refuse to start with debug output in production; the app also enforces this at runtime.
if [ "${APP_ENV:-production}" = "production" ] && [ "${APP_DEBUG:-false}" = "true" ]; then
    echo "  WARNING: APP_DEBUG=true is ignored in production." >&2
    export APP_DEBUG=false
fi

# Create SQLite database if missing
if [ ! -f /app/database/database.sqlite ]; then
    touch /app/database/database.sqlite
fi
chown www-data:www-data /app/database/database.sqlite

# SQLite keeps recent writes in files next to the database. With only the database file
# mounted, those stay in the container and are lost with it.
if grep -q " /app/database/database.sqlite " /proc/self/mountinfo; then
    echo "" >&2
    echo "  WARNING: only the file database.sqlite is mounted, so an update can lose recent changes." >&2
    echo "  Stop the container, then mount the folder it is in: /path/to/folder:/app/database" >&2
    echo "" >&2
fi

# Fix storage permissions
mkdir -p /app/storage/logs /app/storage/framework/sessions /app/storage/framework/views /app/storage/framework/cache

# Run migrations
php /app/artisan migrate --force --no-interaction --realpath --path=/app/migrations

# A sync that was running when the container stopped leaves its locks behind.
# Automatic syncing and alerts would wait until they expire.
php /app/artisan locks:release

# Cache only in production
if [ "$APP_ENV" = "production" ]; then
    php /app/artisan config:cache
    php /app/artisan route:cache
    php /app/artisan view:cache
else
    php /app/artisan config:clear 2>/dev/null || true
    php /app/artisan route:clear 2>/dev/null || true
    php /app/artisan view:clear 2>/dev/null || true
fi

# Hand ownership to the web user
chown -R www-data:www-data /app/storage /app/bootstrap/cache /app/database
chmod -R ug+rwX /app/storage /app/bootstrap/cache

echo ""
echo "  StreamRadar is ready!"
echo ""

# First start: no accounts exist yet. Print a one-time token so the operator
# can create the first administrator on /setup. Nothing is created automatically.
php /app/artisan auth:setup-token --if-needed || true

exec "$@"
