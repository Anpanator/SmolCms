#!/bin/sh
set -eu

PROJECT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
STATE_DIR=${HOME:?HOME must be set}/SmolCms
LOG_DIR=$STATE_DIR/logs
PORT=${SMOLCMS_DEV_PORT:-8080}
HOST_UID=$(id -u)
HOST_GID=$(id -g)

if ! SMOLCMS_COMMIT_HASH=$(git -C "$PROJECT_DIR" rev-parse --short HEAD); then
    echo "SmolCms could not determine the deployed commit hash from git -C $PROJECT_DIR rev-parse --short HEAD." >&2
    exit 1
fi
if [ -z "$SMOLCMS_COMMIT_HASH" ]; then
    echo "SmolCms could not determine the deployed commit hash: git returned an empty value." >&2
    exit 1
fi
# The exported hash feeds Compose's image build arg (baked asset URLs) and the
# container environment (shell meta tag and client version check).
export SMOLCMS_COMMIT_HASH

# SmolCms is deployed with rootless Docker only. An explicit DOCKER_CONTEXT or
# DOCKER_HOST from the caller is checked below; there is no rootful fallback.
. "$PROJECT_DIR/docker/use-rootless-context.sh"

if ! docker info --format '{{json .SecurityOptions}}' 2>/dev/null | grep -q 'rootless'; then
    echo "SmolCms requires a rootless Docker daemon (set DOCKER_CONTEXT=rootless)." >&2
    exit 1
fi

# Rootless Docker maps container gid 0 to the host user's group; other gids
# use subordinate ranges and cannot write host-owned bind mounts.
export SMOLCMS_DEV_GID=0

for data_dir in \
    "$STATE_DIR/db" \
    "$STATE_DIR/upload" \
    "$STATE_DIR/img" \
    "$STATE_DIR/public-img" \
    "$LOG_DIR"
do
    mkdir -p "$data_dir"
    chgrp "$HOST_GID" "$data_dir"
    chmod 2770 "$data_dir"
done

# Older containers may have left host-owned data with no group write access. The
# container joins this host group as its supplemental group, so repair those
# entries before mounting them into the unprivileged container.
for data_dir in \
    "$STATE_DIR/db" \
    "$STATE_DIR/upload" \
    "$STATE_DIR/img" \
    "$STATE_DIR/public-img" \
    "$LOG_DIR"
do
    find "$data_dir" \( -type d -o -type f \) -uid "$HOST_UID" ! -gid "$HOST_GID" \
        -exec chgrp "$HOST_GID" {} +
    find "$data_dir" -type d -uid "$HOST_UID" -exec chmod g+rwx,g+s {} +
    find "$data_dir" -type f -uid "$HOST_UID" -exec chmod g+rw {} +
done

DATABASE_FILE=$STATE_DIR/db/smolcms.sq3
if [ -f "$DATABASE_FILE" ] && [ "$(stat -c %u "$DATABASE_FILE")" = "$(id -u)" ]; then
    chgrp "$(id -g)" "$DATABASE_FILE"
    chmod 0660 "$DATABASE_FILE"
fi

for log_file in "$LOG_DIR"/*.log; do
    if [ -f "$log_file" ] && [ "$(stat -c %u "$log_file")" = "$(id -u)" ]; then
        chgrp "$(id -g)" "$log_file"
        chmod 0660 "$log_file"
    fi
done

# Keep the previous image so a bad deployment can be rolled back with
# `docker tag smolcms:dev-previous smolcms:dev` and a compose restart.
if docker image inspect smolcms:dev >/dev/null 2>&1; then
    docker tag smolcms:dev smolcms:dev-previous
fi

docker compose --file "$PROJECT_DIR/docker/compose.yaml" up --build --detach

printf 'SmolCms dev is running at http://localhost:%s\n' "$PORT"
printf 'Previous image kept as smolcms:dev-previous; backup/restore notes in docs/cli-commands.adoc\n'
