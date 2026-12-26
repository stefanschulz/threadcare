#!/usr/bin/env bash
# A host that cuts a request off while the site is still at it: a gateway before the WordPress 7 site gives up after six
# seconds with 504, as nginx or Apache before PHP-FPM do. The update must still end as what it is, with the check after
# it. Run seed-wordpress.sh and pair-wordpress.sh first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

service=wordpress7
label=$service
data=".cache/stack/slow-$(date +%s)"
mkdir -p "$data"
gateway=threadcare-dev-gateway
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/$service" "$@" </dev/null; }
tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
cleanup() {
    wp option delete tc_slow_download >/dev/null 2>&1 || true
    wp option delete tc_slow_search >/dev/null 2>&1 || true
    setting report || true
    dc exec -T "$service" rm -f /var/www/html/wp-content/mu-plugins/tc-slow.php </dev/null || true
    docker rm -f "$gateway" >/dev/null 2>&1 || true
}
trap cleanup EXIT
# the dummies anew: plugins at 1.0.0 that have updates
prepare() {
    dc cp tests/stack/fixtures/wordpress-dummies.php "$service:/tmp/dummies.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data "$service" php /tmp/dummies.php </dev/null
    wp plugin activate tcpatch >/dev/null 2>&1
    wp plugin deactivate tcfatal >/dev/null 2>&1 || true
}
version() { wp plugin get "$1" --field=version; }

dc up -d --wait "$service" >/dev/null 2>&1
prepare
dc cp tests/stack/fixtures/wordpress-slow.php "$service:/var/www/html/wp-content/mu-plugins/tc-slow.php" >/dev/null 2>&1
dc exec -T "$service" chmod a+r /var/www/html/wp-content/mu-plugins/tc-slow.php </dev/null

docker rm -f "$gateway" >/dev/null 2>&1 || true
dc run -d --no-deps --name "$gateway" -e TC_UPSTREAM="http://$service" -e PHP_CLI_SERVER_WORKERS=6 tools \
    php -S 0.0.0.0:8080 tests/stack/gateway.php >/dev/null 2>&1
sleep 2

setting everything
tc site add wp --pairing-file=".cache/stack/$service.pairing" >/dev/null
# the same site, now behind the gateway
dc run --rm -T --no-deps tools php -r '$f = $argv[1]; $s = json_decode(file_get_contents($f), true); $s["url"] = $argv[2]; file_put_contents($f, json_encode($s));' \
    "$data/sites/wp.json" "http://$gateway:8080/?threadcare=1" </dev/null
tc site set wp backup none >/dev/null
tc check wp >/dev/null

# 1. the download of an active plugin takes longer than the gateway waits; the site is in maintenance meanwhile
wp option update tc_slow_download 15 >/dev/null
answer="$(tc update wp plugin tcpatch/tcpatch.php)"
log_of_gateway="$(docker logs "$gateway" 2>&1 | grep '^gateway' || true)"
expect 'the gateway cut the update off' 'gateway [504] POST' "$log_of_gateway"
expect 'a slow download ends as done' 'done  plugin tcpatch' "$answer"
# whatever ThreadCare said: the site goes on by itself
sleep 15
expect 'and the plugin is updated' '1.0.1' "$(version tcpatch)"
wp option update tc_slow_download 0 >/dev/null

[ "$failed" = 0 ] || die 'An update that was cut off was not reported as what it is'
