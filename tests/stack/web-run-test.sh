#!/usr/bin/env bash
# The proof of stage 2 (docs/PHASE2.md 1): through the web pages of a new instance, with a web server of its own inside
# the tools container and an empty data directory under .cache/stack/. The WordPress site is backed up by a ThreadSafe
# (the repository next door, THREADSAFE_DIR), the Joomla sites are updated without a backup: a run on each, a site that
# allows the report only, and a failed update with its held backup, mail, block and tick. Run seed-* and pair-* for both
# first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

label=wordpress7
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/wordpress7" "$@" </dev/null; }
dc cp tests/stack/fixtures/wordpress-dummies.php wordpress7:/tmp/dummies.php >/dev/null 2>&1
dc exec -T wordpress7 chmod a+r /tmp/dummies.php </dev/null
dc exec -T -u www-data wordpress7 php /tmp/dummies.php </dev/null
wp plugin activate tcpatch >/dev/null 2>&1
setting small

# the ThreadSafe of the stack: a profile of the WordPress 7 site, and a client for ThreadCare
ts() { dc --profile threadsafe exec -T -w /app threadsafe "$@" </dev/null; }
dc --profile threadsafe up -d --build threadsafe >/dev/null 2>&1
ts sh -c 'echo threadcare > /tmp/db'
ts php bin/threadsafe profile show wp7 >/dev/null 2>&1 || ts php bin/threadsafe profile add wp7 --type=wordpress --path=/srv/site \
    --storage=/srv/data/storage/wp7 --db-host=db --db-name=wp7 --db-user=root --db-password-file=/tmp/db >/dev/null
ts php bin/threadsafe api client remove threadcare >/dev/null 2>&1 || true
mkdir -p .cache/stack
ts php bin/threadsafe api client add threadcare --profile=wp7 --url=http://threadsafe/ | grep -o 'tsc1:[A-Za-z0-9_-]*' > .cache/stack/threadsafe.tsc
# allows <service> <report|small|everything>: the setting of a Joomla test site
allows() {
    dc exec -T -u www-data "$1" php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("UPDATE {$c->dbprefix}extensions SET params = \x27{\"pairing\":1,\"allows\":\"" . $argv[1] . "\"}\x27 WHERE element = \x27threadcare\x27");' "$2" </dev/null
}
# pending dummy updates on a Joomla site: <service> <port>
dummies() {
    dc cp tests/stack/fixtures/joomla-dummies.php "$1:/tmp/dummies.php" >/dev/null 2>&1
    dc exec -T "$1" chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data "$1" php /tmp/dummies.php "$2" </dev/null
    for name in tcpatch tctemplate; do
        dc exec -T -u www-data "$1" php /var/www/html/cli/joomla.php extension:install --path="/tmp/$name.zip" </dev/null >/dev/null
    done
    dc exec -T -u www-data "$1" php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("DELETE FROM {$c->dbprefix}updates WHERE element LIKE \x27tc%\x27");
        $d->query("UPDATE {$c->dbprefix}update_sites SET last_check_timestamp = 0 WHERE name LIKE \x27tc%\x27");' </dev/null
}
dummies joomla5 8710
dummies joomla6 8711
allows joomla5 small
allows joomla6 report
wp plugin activate tcfatal >/dev/null 2>&1
dc up -d --wait mailpit >/dev/null 2>&1
data=".cache/stack/web-$(date +%s)"
mkdir -p "$data"
out="$(dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c \
    'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1; php tests/stack/web-run.php' </dev/null 2>&1 | grep -vE '^ Container' || true)"
printf '%s\n' "$out"
grep -q '^FAIL' <<<"$out" && failed=1
grep -q '^ok    and the backup is released' <<<"$out" || failed=1
# the site that was taken down on purpose works again
wp plugin deactivate tcfatal --skip-plugins=tcfatal >/dev/null 2>&1
setting report
allows joomla5 report
[ "$failed" = 0 ] || die 'The update through the web pages did not do what it should'
