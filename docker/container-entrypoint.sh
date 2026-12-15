#!/usr/bin/env -S --default-signal=INT --default-signal=TERM --default-signal=QUIT bash
# POSIX non-interactive bash cannot trap signals ignored on entry, so reset
# stop signals inherited from launchers such as IDE test runners before bash starts.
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
# the same processing lock as an operator-triggered batch. Its stdout/stderr
# stays attached so bootstrap failures and diagnostics reach the container logs.
php "$APP_ROOT/src/app.php" --worker 100 &
image_worker_pid=$!

php-fpm -F --fpm-config /usr/local/etc/php-fpm.conf &
php_fpm_pid=$!
nginx -g 'daemon off;' -c /etc/nginx/nginx.conf &
nginx_pid=$!

shutting_down=0

shutdown() {
    if [[ $shutting_down -eq 1 ]]; then
        return
    fi
    shutting_down=1
    # Ignore repeated stop signals while draining so they cannot interrupt the
    # wait for nginx below.
    trap '' INT TERM QUIT
    # The image worker has no graceful mode, so it stops immediately.
    kill -s TERM "$image_worker_pid" 2>/dev/null || true
    # Let nginx finish active requests, including uploads whose bodies it is
    # still receiving, and exit before PHP-FPM stops so nginx can still reach
    # upstream for those requests.
    kill -s QUIT "$nginx_pid" 2>/dev/null || true
    wait "$nginx_pid" 2>/dev/null || true
    kill -s QUIT "$php_fpm_pid" 2>/dev/null || true
}

trap 'shutdown' INT
trap 'shutdown' TERM
trap 'shutdown' QUIT

if wait -n "$php_fpm_pid" "$nginx_pid" "$image_worker_pid"; then
    status=0
else
    status=$?
fi
if [[ $shutting_down -eq 1 ]]; then
    status=0
elif ! kill -0 "$image_worker_pid" 2>/dev/null; then
    # The worker is not expected to exit while the container runs: force a
    # non-zero exit so the container restart policy restarts it instead of
    # leaving uploads pending silently.
    if [[ $status -eq 0 ]]; then
        status=1
    fi
fi

shutdown
wait "$php_fpm_pid" 2>/dev/null || true
wait "$nginx_pid" 2>/dev/null || true
wait "$image_worker_pid" 2>/dev/null || true
exit "$status"
