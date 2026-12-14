#!/usr/bin/env bash
set -eu

umask 0007

APP_ROOT=${APP_ROOT:-/var/www/html}
DATABASE_FILE=$APP_ROOT/private/db/smolcms.sq3

mkdir -p \
    "$APP_ROOT/private/db" \
    "$APP_ROOT/private/img" \
    "$APP_ROOT/private/logs" \
    "$APP_ROOT/private/upload/img" \
    "$APP_ROOT/private/upload/tmp" \
    /tmp/nginx/client_body \
    /tmp/nginx/fastcgi \
    /tmp/nginx/proxy \
    /tmp/nginx/scgi \
    /tmp/nginx/uwsgi

php "$APP_ROOT/src/app.php" --init-db
php "$APP_ROOT/src/app.php" --migrations --noconfirm

for file_path in "$DATABASE_FILE" "$APP_ROOT"/private/logs/*.log
do
    if [[ -f "$file_path" && -O "$file_path" ]]; then
        chmod 0660 "$file_path"
    fi
done

# Long-running background worker: one process, one database connection, and
# the same processing lock as an operator-triggered batch.
php "$APP_ROOT/src/app.php" --worker 100 >/dev/null 2>&1 &
image_worker_pid=$!

php-fpm -F --fpm-config /usr/local/etc/php-fpm.conf &
php_fpm_pid=$!
nginx -g 'daemon off;' -c /etc/nginx/nginx.conf &
nginx_pid=$!

shutting_down=0

shutdown() {
    local signal=${1:-TERM}
    if [[ $shutting_down -eq 1 ]]; then
        return
    fi
    shutting_down=1
    kill -s "$signal" "$php_fpm_pid" "$nginx_pid" "$image_worker_pid" 2>/dev/null || true
}

trap 'shutdown INT' INT
trap 'shutdown TERM' TERM
trap 'shutdown QUIT' QUIT

if wait -n "$php_fpm_pid" "$nginx_pid"; then
    status=0
else
    status=$?
fi
if [[ $shutting_down -eq 1 ]]; then
    status=0
fi

shutdown
wait "$php_fpm_pid" 2>/dev/null || true
wait "$nginx_pid" 2>/dev/null || true
wait "$image_worker_pid" 2>/dev/null || true
exit "$status"
