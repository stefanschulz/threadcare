#!/usr/bin/env bash
# A host that cuts a request off while the site is still at it: a gateway before the WordPress 7 site gives up after six
# seconds with 504, as nginx or Apache before PHP-FPM do. The update must still end as what it is, with the check after
# it. Run seed-wordpress.sh, pair-wordpress.sh, seed-joomla.sh and pair-joomla.sh first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

service=wordpress7
label=$service
data=".cache/stack/slow-$(date +%s)"
mkdir -p "$data"
gateway=threadcare-dev-gateway
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path=/wordpress7 "$@" </dev/null; }
tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
jsql() { dc exec -T -u www-data joomla6 php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db); $d->query(str_replace("#__", $c->dbprefix, $argv[1]));' "$1" </dev/null; }
joomla_allows() { jsql "UPDATE #__extensions SET params = '{\"pairing\":1,\"allows\":\"$1\"}' WHERE element = 'threadcare'"; }
cleanup() {
    wp option delete tc_slow_download >/dev/null 2>&1 || true
    wp option delete tc_slow_search >/dev/null 2>&1 || true
    wp option delete tc_die_search >/dev/null 2>&1 || true
    setting report || true
    dc exec -T wordpress7 rm -f /var/www/html/wp-content/mu-plugins/tc-slow.php </dev/null || true
    jsql "UPDATE #__update_sites SET location = REPLACE(location, '/slow.php', '/tcpatch.xml') WHERE name = 'tcpatch'" >/dev/null 2>&1 || true
    joomla_allows report >/dev/null 2>&1 || true
    dc exec -T joomla6 rm -f /var/www/html/tc-test/slow.php /var/www/html/tc-test/seconds </dev/null 2>/dev/null || true
    docker rm -f "$gateway" >/dev/null 2>&1 || true
}
trap cleanup EXIT
# start_gateway <service>: a gateway before that test site, in place of an earlier one
start_gateway() {
    docker rm -f "$gateway" >/dev/null 2>&1 || true
    dc run -d --no-deps --name "$gateway" -e TC_UPSTREAM="http://$1" -e PHP_CLI_SERVER_WORKERS=6 tools \
        php -S 0.0.0.0:8080 tests/stack/gateway.php >/dev/null 2>&1
    sleep 2
}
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

start_gateway "$service"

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

# 2. the connector searches for updates for longer than the gateway waits, before it begins: asked then, the site must
# know the job, and the run must end with each update done and checked
prepare
tc check wp >/dev/null
wp option update tc_slow_search 15 >/dev/null
answer="$(tc update wp plugin tcpatch/tcpatch.php plugin tcmajor/tcmajor.php)"
expect 'a slow search ends as done, not as skipped' 'done  plugin tcpatch' "$answer"
expect 'the next component too' 'done  plugin tcmajor' "$answer"
sleep 15
expect 'and both are updated' '1.0.1 2.0.0' "$(version tcpatch) $(version tcmajor)"
wp option update tc_slow_search 0 >/dev/null

# a request that dies while the connector still searches leaves the job refused: nothing was touched
prepare
wp option update tc_die_search 1 >/dev/null
job="$(id dies)"
probe update "$job" plugin tcpatch/tcpatch.php 1.0.0 1.0.1 >/dev/null || true
expect 'a request that dies during the search leaves the job refused' 'before the update began' "$(probe status "$job")"
expect 'and nothing was changed' '1.0.0' "$(version tcpatch)"
wp option update tc_die_search 0 >/dev/null

# 3. the same on Joomla, call by call: its connector searches only when its list is older than an hour, which it is not
# right after ThreadCare has read the site
service=joomla6
label=$service
dc up -d --wait "$service" >/dev/null 2>&1
dc cp tests/stack/fixtures/joomla-dummies.php joomla6:/tmp/dummies.php >/dev/null 2>&1
dc exec -T joomla6 chmod a+r /tmp/dummies.php </dev/null
dc exec -T -u www-data joomla6 php /tmp/dummies.php 8711 </dev/null
dc exec -T -u www-data joomla6 php /var/www/html/cli/joomla.php extension:install --path=/tmp/tcpatch.zip </dev/null >/dev/null
dc cp tests/stack/fixtures/joomla-slow-server.php joomla6:/var/www/html/tc-test/slow.php >/dev/null 2>&1
dc exec -T joomla6 chmod a+r /var/www/html/tc-test/slow.php </dev/null
# forget what was found, and let the server of the dummy be the slow one
forget() {
    jsql "DELETE FROM #__updates WHERE element LIKE 'tc%'"
    jsql "UPDATE #__update_sites SET location = REPLACE(location, '/tcpatch.xml', '/slow.php') WHERE name = 'tcpatch'"
    jsql "UPDATE #__update_sites SET last_check_timestamp = 0"
}
joomla_allows everything
start_gateway "$service"
via() { dc run --rm -T --no-deps -e TC_VIA="http://$gateway:8080" tools php tests/stack/update-probe.php "$service" "$@" </dev/null 2>/dev/null | tail -1; }
forget
expect 'the dummy is offered' '"offered":"1.0.1"' "$(probe inventory)"
dc exec -T joomla6 sh -c 'echo 15 > /var/www/html/tc-test/seconds' </dev/null
forget
job="$(id joomla)"
expect 'the gateway cut the update off' '504' "$(via update "$job" extension plugin:content:tcpatch:0 1.0.0 1.0.1)"
expect 'the site knows the job while it still searches' '"state":"running"' "$(via status "$job")"
# the search, and once more where Joomla asks the server of the dummy for the package
sleep 40
expect 'and the job ends as done' '"state":"done"' "$(via status "$job")"

[ "$failed" = 0 ] || die 'An update that was cut off was not reported as what it is'
