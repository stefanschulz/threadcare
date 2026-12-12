#!/usr/bin/env bash
# Shared helpers of the Docker test stack (sourced by the other scripts in this directory).

set -euo pipefail

# Git Bash on Windows would rewrite paths such as /var/www/html in docker arguments.
export MSYS_NO_PATHCONV=1
export MSYS2_ARG_CONV_EXCL='*'

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
COMPOSE_FILE=".docker/docker-compose.yml"

# dc <args>: docker compose with all profiles of the stack
dc() {
    docker compose -f "$COMPOSE_FILE" --profile tools --profile joomla --profile wordpress "$@"
}

log() {
    printf '\033[1;34m==>\033[0m %s\n' "$*" >&2
}

die() {
    printf '\033[1;31merror:\033[0m %s\n' "$*" >&2
    exit 1
}

# start_db <database>...: start the database server and create the databases
start_db() {
    local database
    dc up -d --wait db >/dev/null
    for database in "$@"; do
        dc exec -T db sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "$1"' sh \
            "CREATE DATABASE IF NOT EXISTS $database CHARACTER SET utf8mb4"
    done
}

# wait_until <seconds> <what> <command>...: repeat the command until it succeeds
wait_until() {
    local seconds="$1" what="$2" i=0
    shift 2
    until "$@" >/dev/null 2>&1; do
        i=$((i + 1))
        [ "$i" -ge "$seconds" ] && die "Gave up after $seconds s waiting for $what"
        sleep 1
    done
}
