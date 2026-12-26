#!/bin/sh
set -eu

if [ "${DB_CONNECTION:-}" != mysql ] || [ "${DB_DATABASE:-}" != vibeloom_ecom ] || [ -n "${DB_URL:-}" ]; then
    echo "Expected mysql database vibeloom_ecom without a DB_URL override." >&2
    exit 1
fi

: "${APP_KEY:?Set a dedicated Laravel application key}"
: "${DB_HOST:?Missing TiDB host}"
: "${DB_USERNAME:?Missing TiDB username}"
: "${DB_PASSWORD:?Missing TiDB password}"
test -r "${MYSQL_ATTR_SSL_CA:?Missing CA bundle}"
export APP_URL="${APP_URL:-${RENDER_EXTERNAL_URL:?Missing public URL}}"

php artisan migrate --force --no-interaction
exec apache2-foreground
