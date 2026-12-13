#!/usr/bin/env bash
# The update of WordPress itself, on a site that is made anew for every release it starts from (port 8723). It removes only
# that site, its volume and its database "wpcore".
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh
service=wordpresscore
mkdir -p .cache/stack
archive="$(dc run --rm -T --no-deps tools php tools/build-connector.php wordpress | tr -d '\r' | tail -1)"
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path=/wordpresscore "$@" </dev/null; }
remove() {
    dc rm -sf wordpresscore >/dev/null 2>&1
    docker volume rm threadcare-dev_wordpresscore_data >/dev/null 2>&1 || true
}

# <image tag>:<which offer: wordpress is the installed branch, wordpress-major the newest of all>
for start in ${1:-6.0-php7.4-apache:wordpress 6-php8.4-apache:wordpress-major 7.1-php8.4-apache:wordpress-major}; do
    tag="${start%:*}" offer="${start#*:}" label="$start"
    export WORDPRESSCORE_TAG="$tag"
    remove
    start_db
    dc exec -T db sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS wpcore; CREATE DATABASE wpcore CHARACTER SET utf8mb4"' </dev/null
    dc up -d wordpresscore >/dev/null 2>&1
    wait_until 120 "the files of WordPress $tag" dc exec -T wordpresscore \
        sh -c 'test -f /var/www/html/wp-includes/version.php && test "$(stat -c %U /var/www/html/index.php)" = www-data'
    dc exec -T db sh -c 'echo "$MARIADB_ROOT_PASSWORD"' \
        | dc run --rm -T --no-deps --user 33:33 tools wp --path=/wordpresscore config create --force --dbname=wpcore --dbuser=root --dbhost=db --prompt=dbpass >/dev/null
    dc run --rm -T --no-deps --user 33:33 -e SITE_ADMIN_PASSWORD="${SITE_ADMIN_PASSWORD:-Seed-admin-0123456789}" tools \
        sh -c 'printf "%s\n" "$SITE_ADMIN_PASSWORD" | wp --path=/wordpresscore core install --url=http://localhost:8723 --title=Core \
            --admin_user=seedadmin --admin_email=admin@example.com --skip-email --prompt=admin_password' </dev/null >/dev/null
    wp config set AUTOMATIC_UPDATER_DISABLED true --raw >/dev/null
    wp plugin install "$archive" --force --activate >/dev/null || die 'The connector could not be installed'
    wp eval 'add_option("threadcare_secret", ThreadCare\Protocol\Pairing::secret(), "", "no");
        echo ThreadCare\Protocol\Pairing::encode("http://wordpresscore/?threadcare=1", get_option("threadcare_secret")), "\n";' >.cache/stack/wordpresscore.pairing

    inventory="$(backend inventory)"
    core="$(sed -n "s/.*\"kind\":\"core\",\"id\":\"$offer\",\"name\":\"[^\"]*\",\"installed\":\"\([^\"]*\)\",\"offered\":\"\([^\"]*\)\".*/\1 \2/p" <<<"$inventory")"
    [ -n "$core" ] || die "WordPress $tag is offered no such update: ${inventory:0:700}"
    read -r from to <<<"$core"
    log "WordPress $from, offered $to"
    job="$(id core)"

    setting report
    expect 'report only refuses' '"state":"refused"' "$(backend update "$(id r)" core "$offer" "$from" "$to")"
    # TC_RUN=1: instead of the single calls, the whole run as ThreadCare makes it
    setting everything
    if [ -n "${TC_RUN:-}" ]; then
        data=".cache/stack/core-$(date +%s)"
        mkdir -p "$data"
        tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
        tc site add core --pairing-file=.cache/stack/wordpresscore.pairing >/dev/null
        tc site set core backup none >/dev/null
        answer="$(tc update core core "$offer")"
        expect 'a run updates the core' "done  core $offer  $from -> $to" "$answer"
        expect 'and ends well' ' done' "$(head -1 <<<"$(tc runs core)")"
        continue
    fi
    setting everything
    expect 'the files are updated' '"step":"database"' "$(backend update "$job" core "$offer" "$from" "$to")"
    answer="$(backend status "$job")"
    expect 'the update is finished' '"state":"done"' "$answer"
    expect 'the new version runs' "\"version\":\"$to\"" "$answer"
    expect 'WordPress agrees' "$to" "$(wp core version)"
    expect 'the front page answers' 200 "$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8723/)"
    expect 'the login page answers' 200 "$(curl -s -o /dev/null -w '%{http_code}' http://localhost:8723/wp-login.php)"
    expect 'no maintenance file is left' 'gone' "$(dc exec -T wordpresscore sh -c 'test -f /var/www/html/.maintenance || echo gone' </dev/null)"
done
[ "$failed" = 0 ] || die 'The update of WordPress did not do what it should'
remove
