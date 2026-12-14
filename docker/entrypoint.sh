#!/bin/sh
set -e

cd /var/www/html

# Serve on the port VPSPilot names in $PORT, or 8080 when it names none. Its
# health check knocks on that port; anything else answers "connection reset".
case "${PORT:-}" in
    '' | *[!0-9]*) port=8080 ;;
    *) port=$PORT ;;
esac
sed -i "s/listen [0-9]* default_server;/listen $port default_server;/" /etc/nginx/http.d/default.conf

# storage/app may be a mounted volume that starts empty; Laravel will not make this tree itself.
mkdir -p storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data storage bootstrap/cache

su-exec www-data php artisan config:cache
su-exec www-data php artisan route:cache
su-exec www-data php artisan view:cache
su-exec www-data php artisan event:cache

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    su-exec www-data php artisan migrate --force
fi

exec "$@"
