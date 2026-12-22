#!/bin/sh
set -eu

cd /var/www/html

if [ ! -f .env ]; then
    cp .env.example .env
fi

if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist
fi

if ! grep -Eq '^APP_KEY=base64:.+' .env; then
    php artisan key:generate --force --ansi
fi

echo "Waiting for MariaDB..."
i=0
until php -r 'try { new PDO("mysql:host=".getenv("DB_HOST").";port=".getenv("DB_PORT").";dbname=".getenv("DB_DATABASE"), getenv("DB_USERNAME"), getenv("DB_PASSWORD")); } catch (Throwable $e) { exit(1); }'; do
    i=$((i + 1))
    if [ "$i" -ge 60 ]; then
        echo "MariaDB did not become ready." >&2
        exit 1
    fi
    sleep 2
done

mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    storage/app/public \
    bootstrap/cache
chmod -R ugo+rwX storage bootstrap/cache || true

php artisan migrate --force --no-interaction
php artisan db:seed --class=DemoSeeder --force --no-interaction
# The seeder runs as root and creates storage/app/public/signatures; make everything it created
# writable for Apache (www-data) too, or later uploads fail.
mkdir -p storage/app/public/signatures storage/app/public/branding storage/app/public/school-logos
chmod -R ugo+rwX storage bootstrap/cache || true
# Images are served by the /media route, so the app no longer depends on this link.
php artisan storage:link --no-interaction || true

exec "$@"
