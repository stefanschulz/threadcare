#!/usr/bin/env bash
# THROW-AWAY (spike 5): snapshots of a test site, and killing PHP in the middle of an update.
source "$(dirname "${BASH_SOURCE[0]}")/../../../tests/stack/lib.sh"

# snapshot <service> <database>  /  restore <service> <database>
snapshot() {
    dc exec -T "$1" tar -C /var/www/html -cf /tmp/snap.tar .
    dc exec -T db sh -c 'mariadb-dump -uroot -p"$MARIADB_ROOT_PASSWORD" "$1" > "/tmp/$1.sql"' sh "$2"
}

restore() {
    dc exec -T "$1" sh -c 'find /var/www/html -mindepth 1 -delete && tar -C /var/www/html -xpf /tmp/snap.tar && apache2ctl -k graceful' 2>/dev/null
    dc exec -T db sh -c 'mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE $1; CREATE DATABASE $1 CHARACTER SET utf8mb4" && mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" "$1" < "/tmp/$1.sql"' sh "$2"
    sleep 2
}

# killer <service> <delay in s> <directories...>: waits for the first change below the directories, then kills every Apache worker
killer() {
    local service="$1" delay="$2"
    shift 2
    dc exec -T "$service" sh -c 'cd /var/www/html; touch /tmp/mark; delay=$1; shift; i=0
        while [ -z "$(find "$@" -cnewer /tmp/mark -print -quit 2>/dev/null)" ]; do i=$((i+1)); [ $i -gt 1500 ] && { echo "killer: nothing changed"; exit 0; }; sleep 0.02; done
        sleep "$delay"; pkill -9 -P 1 apache2 2>/dev/null || for p in /proc/[0-9]*; do [ "$(cat $p/comm)" = apache2 ] && [ "${p#/proc/}" != 1 ] && kill -9 "${p#/proc/}"; done; echo "killer: killed ${delay}s after the first change"' sh "$delay" "$@"
}
