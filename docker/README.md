# Docker images

## Build dependencies

- Docker Engine with a reachable daemon and Docker Compose v2; Compose builds
  the Dockerfile target used by the development service.
- POSIX shell, GNU coreutils, and findutils for `deploy.sh` (`stat`, `chgrp`, `chmod`, `find`).
- `git` for `deploy.sh`, which derives the deployed short commit hash from the
  repository.
- Network access to pull `php:8.6-fpm` and `composer:2` and install build packages.
- The tracked `composer.lock`; the image runs a locked `composer install` so
  repeated builds resolve the same dependency versions.

The Dockerfile ships a single `dev` target on the Nginx/PHP-FPM base. It uses
the unprivileged `10001:10001` account and listens on container port `8080`.
The supplied Compose service runs this target with a read-only root filesystem
and writable bind mounts for database, uploads, images, public thumbnails, and
logs. There is no production image or Compose deployment; use the manual-host
setup if a different runtime profile is required. PHP's `display_errors` is
derived from `APP_DEBUG` by `src/app.php`, so the image ini file only covers
startup diagnostics.

## Local development

Run from the project root:

```sh
./deploy.sh
```

The script selects the `rootless` Docker context when available (unless
`DOCKER_CONTEXT` or `DOCKER_HOST` is set), prepares writable host state
directories, exports `SMOLCMS_COMMIT_HASH` from
`git -C "$PROJECT_DIR" rev-parse --short HEAD`, then uses Compose to build the
`dev` target and start `smolcms-dev` at <http://localhost:8080>. Compose passes
`SMOLCMS_COMMIT_HASH` both as a build arg and into the container environment.
The build arg rewrites image copies of the HTML shell, JavaScript import/export
specifiers, and CSS import and URL references to append `?v=<hash>` before
`--generate-js-integrity` computes SRI, so every JavaScript and CSS request URL
names the deployed revision and caches are invalidated per deployment; changing
the build arg invalidates the rewritten image layer. The image build also runs
`--validate-application`, so broken route or service wiring fails the build.
The runtime environment
feeds the shell meta tag and stale-client check, so the PHP web process, CLI
startup work, and background worker see the deployed revision through
`getenv()`/`$_ENV`; an empty value means unversioned/local mode. Rebuild after a
new commit, for example with `./deploy.sh`, to pass the new hash. The port binds
to localhost only;
set `SMOLCMS_DEV_PORT` to change it. The default `ALLOWED_HOSTS` covers
`localhost`, `127.0.0.1`, and `[::1]`, so local development and the Compose
healthcheck work unchanged; add any other public hostname to `ALLOWED_HOSTS`
in `config.local.php`, and remember that an empty or invalid list aborts
startup. Because browser same-origin checks use the `Sec-Fetch-Site` signal
rather than the forwarded `Host` port, port mappings need no application
configuration for those clients. Session clients without Fetch Metadata rely
on `ALLOWED_ORIGINS` or the CSRF token; the same exact-origin list controls
`Access-Control-Allow-Origin` for cross-origin API uploads. When TLS terminates in front of the
container, forward `X-Forwarded-Proto` and add the proxy's address or CIDR
range to `TRUSTED_PROXIES`; only that trusted peer's right-most forwarded
scheme is used for secure-cookie decisions and generated request URLs. The
same list gates the right-most `X-Forwarded-For` value used for client
addresses. List the external proxy as PHP sees it in `REMOTE_ADDR`, and make
sure it overwrites or appends the forwarded headers instead of passing
client-supplied values through unchanged.

SQLite data, uploads, generated images, and logs persist below `~/SmolCms`
(`db`, `upload`, `img`, `public-img`, and `logs`). User accounts and sessions
live in the SQLite database, so replacing the container does not log users out.
The script creates these directories with setgid group-write permissions and repairs group permissions
on existing host-owned data for the rootless container user. Rootless Docker
maps container gid 0 to that host user's group, which is why the Compose
service joins gid 0 rather than a dedicated host group. `src/app.php` sets
`display_errors` from `APP_DEBUG`; application error responses still stay empty
unless `APP_DEBUG` is explicitly enabled.

On startup the container initializes an empty database, applies pending
migrations, and starts a long-running background worker that processes up to 100 pending
images periodically and runs audit log cleanup on startup and hourly. The entrypoint supervises PHP-FPM, nginx, and the worker;
if the worker exits unexpectedly the container stops non-zero so the Compose
restart policy restarts it, and the worker's stdout/stderr stays attached to the
container logs instead of being discarded. Nginx and PHP errors are written to
the mounted logs directory. Containers stop with `SIGQUIT` (`STOPSIGNAL SIGQUIT`):
the entrypoint traps `INT`, `TERM`, and `QUIT`. On any of them it stops the image
worker immediately with `SIGTERM`, sends `SIGQUIT` to nginx, and waits for nginx
to exit before sending `SIGQUIT` to PHP-FPM. That order lets nginx finish active
requests, including uploads whose bodies are still being received, and hand them
to a still-running PHP-FPM. In-flight requests can then finish within the stop
grace period (Docker's default is 10 seconds, after which it sends `SIGKILL`;
PHP-FPM's `process_control_timeout` is set to the same 10 seconds so it waits for
active requests instead of escalating immediately). The entrypoint waits for
PHP-FPM and the worker to exit and exits cleanly. The `SIGQUIT` stop signal is
also forwarded correctly through Compose's `init` process.
`deploy.sh` keeps the previous build as `smolcms:dev-previous` for a
rollback and Compose polls `/healthz` through its healthcheck.

After preparing the host directories, Compose can also be run directly with
the rootless context, the mapped group, and the deployed commit hash. The
exported hash supplies both the image build arg (baked asset URLs) and the
container runtime environment:

```sh
SMOLCMS_COMMIT_HASH=$(git rev-parse --short HEAD) \
  DOCKER_CONTEXT=rootless SMOLCMS_DEV_GID=0 \
  docker compose -f docker/compose.yaml up --build -d
```

If `SMOLCMS_COMMIT_HASH` is unset, Compose supplies an empty value for both the
build arg and the container environment, and the image runs in
unversioned/local mode.
