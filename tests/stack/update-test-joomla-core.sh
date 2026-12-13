#!/usr/bin/env bash
# The update of Joomla itself, on a site that is made anew for every release it starts from (port 8713). It removes only
# that site and its database "joomlacore". The images install Joomla themselves, which takes a while.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

failed=0
mkdir -p .cache/stack
archive="$(dc run --rm -T --no-deps tools php tools/build-connector.php joomla | tr -d '\r' | tail -1)"
fresh() {
    dc rm -sfv joomlacore >/dev/null 2>&1
    start_db
    dc exec -T db sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "DROP DATABASE IF EXISTS joomlacore; CREATE DATABASE joomlacore CHARACTER SET utf8mb4"' </dev/null
}
site() { dc exec -T -u www-data joomlacore "$@" </dev/null; }
setting() {
    site php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("UPDATE {$c->dbprefix}extensions SET params = \x27{\"pairing\":1,\"allows\":\"" . $argv[1] . "\"}\x27 WHERE element = \x27threadcare\x27");' "$1"
}
probe() { dc run --rm -T --no-deps tools php tests/stack/update-probe.php joomlacore "$@" </dev/null 2>&1 | tail -1; }
expect() {
    if [[ "$3" == *"$2"* ]]; then
        echo "ok    $tag: $1"
    else
        echo "FAIL  $tag: $1: ${3:0:600}"
        failed=1
    fi
}
# field <name> <answer>
field() { sed -n "s/.*\"$1\":\"\([^\"]*\)\".*/\1/p" <<<"$2"; }
status_of() { curl -s -o /dev/null -w '%{http_code}' "http://localhost:8713$1"; }

for tag in ${1:-5.4-php8.3-apache 6-php8.4-apache 5.2-php8.1-apache}; do
    export JOOMLACORE_TAG="$tag"
    fresh
    dc up -d joomlacore >/dev/null 2>&1
    wait_until 240 "the installation of Joomla $tag" dc exec -T joomlacore test -f /var/www/html/configuration.php
    wait_until 120 'its front page' curl --fail --silent --output /dev/null http://localhost:8713/
    dc cp ".${archive#/app}" joomlacore:/tmp/connector.zip >/dev/null 2>&1
    dc cp tests/stack/pair-joomla-inside.php joomlacore:/tmp/pair.php >/dev/null 2>&1
    dc exec -T joomlacore chmod a+r /tmp/connector.zip /tmp/pair.php </dev/null
    site php /var/www/html/cli/joomla.php extension:install --path=/tmp/connector.zip >/dev/null
    site php /tmp/pair.php 'http://joomlacore/index.php?threadcare=1' >.cache/stack/joomlacore.pairing

    inventory="$(probe inventory)"
    core="$(sed -n 's/.*"kind":"core","id":"joomla","name":"Joomla","installed":"\([^"]*\)","offered":"\([^"]*\)".*/\1 \2/p' <<<"$inventory")"
    [ -n "$core" ] || die "Joomla $tag is offered no update: ${inventory:0:600}"
    read -r from to <<<"$core"
    log "Joomla $from, offered $to"
    job="test-core-$(date +%s%N)"

    setting report
    expect 'report only refuses' '"state":"refused"' "$(probe update "$job-r" core joomla "$from" "$to")"
    # TC_RUN=1: instead of the single calls, the whole run as ThreadCare makes it
    setting everything
    if [ -n "${TC_RUN:-}" ]; then
        data=".cache/stack/core-$(date +%s)"
        mkdir -p "$data"
        tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
        tc site add core --pairing-file=.cache/stack/joomlacore.pairing >/dev/null
        tc site set core backup none >/dev/null
        answer="$(tc update core core joomla)"
        expect 'a run updates the core' "done  core joomla  $from -> $to" "$answer"
        expect 'and ends well' ' done' "$(head -1 <<<"$(tc runs core)")"
        continue
    fi
    setting everything
    answer="$(probe update "$job" core joomla "$from" "$to")"
    expect 'the package is fetched' '"step":"extract"' "$answer"
    password="$(field password "$answer")"
    expect 'nothing is finished before the extraction' '"state":"running"' "$(probe status "$job")"
    expect 'the package is unpacked' 'extracted' "$(dc run --rm -T --no-deps tools php tests/stack/update-probe.php joomlacore extract "$password" </dev/null 2>&1 | grep -m1 -E 'extracted|Exception|rror')"
    answer="$(probe status "$job")"
    expect 'the update is finished' '"state":"done"' "$answer"
    expect 'the new version runs' "\"version\":\"$to\"" "$answer"
    [[ "$answer" == *password* ]] && expect 'the password is gone' 'no password' "$answer"
    expect 'the inventory reads the new version' "\"installed\":\"$to\"" "$(probe inventory)"
    expect 'the front page answers' 200 "$(status_of /)"
    expect 'the administrator login answers' 200 "$(status_of /administrator/)"
    expect 'the files of the update are gone' 'gone' "$(site sh -c 'test -f /var/www/html/administrator/components/com_joomlaupdate/update.php || echo gone')"
done
[ "$failed" = 0 ] || die 'The update of Joomla did not do what it should'
dc rm -sfv joomlacore >/dev/null 2>&1
