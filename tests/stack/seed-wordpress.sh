#!/usr/bin/env bash
# Starts the WordPress test sites (7 on port 8720, 6 on port 8721, 6.0 on PHP 7.4 on port 8722) and installs them with WP-CLI. Idempotent.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "Starting the database and the WordPress sites"
start_db wp7 wp6 wpfloor
dc up -d wordpress7 wordpress6 wordpressfloor >/dev/null

# wp_in <directory in the tools container> <arguments>: WP-CLI as www-data, so that the site can still update its own files
wp_in() {
    local directory="$1"
    shift
    dc run --rm -T --no-deps --user 33:33 tools wp --path="$directory" "$@"
}

# seed_site <service> <database> <port> <title>
seed_site() {
    local service="$1" database="$2" port="$3" title="$4"

    # the entrypoint copies the files as root and then hands them over to www-data
    wait_until 120 "the files of $service" dc exec -T "$service" \
        sh -c 'test -f /var/www/html/wp-includes/version.php && test "$(stat -c %U /var/www/html/index.php)" = www-data'

    if wp_in "/$service" core is-installed >/dev/null 2>&1; then
        log "$service is already installed"
    else
        log "Installing $title"
        dc exec -T db sh -c 'echo "$MARIADB_ROOT_PASSWORD"' \
            | wp_in "/$service" config create --force --dbname="$database" --dbuser=root --dbhost=db --prompt=dbpass >/dev/null
        dc run --rm -T --no-deps --user 33:33 -e SITE_ADMIN_PASSWORD="${SITE_ADMIN_PASSWORD:-Seed-admin-0123456789}" tools \
            sh -c 'printf "%s\n" "$SITE_ADMIN_PASSWORD" | wp --path="$1" core install --url="$2" --title="$3" \
                --admin_user=seedadmin --admin_email=admin@example.com --skip-email --prompt=admin_password' \
            sh "/$service" "http://localhost:$port" "$title" >/dev/null
    fi

    # a test site keeps its pending updates until a spike or a test runs them
    wp_in "/$service" config set AUTOMATIC_UPDATER_DISABLED true --raw >/dev/null

    wait_until 120 "the front page of $service" curl --fail --silent --output /dev/null "http://localhost:$port/"
    log "$service is up at http://localhost:$port/"
}

seed_site wordpress7 wp7 8720 "Seeded WordPress 7"
seed_site wordpress6 wp6 8721 "Seeded WordPress 6"
seed_site wordpressfloor wpfloor 8722 "Seeded WordPress 6.0"
