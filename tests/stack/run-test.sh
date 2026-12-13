#!/usr/bin/env bash
# A whole run as ThreadCare makes it (bin/threadcare update): check, update, check, history, and a forced failure with its
# mail. On the WordPress and the Joomla test site; run seed-* and pair-* for both first. Each call has a data directory of
# its own under .cache/stack/. Mail goes to Mailpit (http://localhost:8701).
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

data=".cache/stack/run-$(date +%s)"
mkdir -p "$data"
printf '{"to":"owner@example.com","from":"threadcare@example.com","transport":"smtp","host":"mailpit","port":1025,"security":"none","summary":"weekly"}' >"$data/mail.json"
dc up -d --wait mailpit >/dev/null 2>&1
tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }   # a failed run ends with 1: that is looked at in its text
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/wordpress7" "$@" </dev/null; }
prepare() {
    dc cp tests/stack/fixtures/wordpress-dummies.php wordpress7:/tmp/dummies.php >/dev/null 2>&1
    dc exec -T wordpress7 chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data wordpress7 php /tmp/dummies.php </dev/null
    wp plugin activate tcpatch tcfatal >/dev/null 2>&1
}

label=wordpress7
prepare
setting everything
tc site add wp --pairing-file=.cache/stack/wordpress7.pairing >/dev/null
expect 'nothing is updated before a backup source is chosen' 'No backup source' "$(tc update wp plugin tcpatch/tcpatch.php)"
tc site set wp backup none >/dev/null
answer="$(tc update wp plugin tcpatch/tcpatch.php theme tctheme translation plugin:tcpatch:de_DE)"
expect 'a run updates all chosen' ' done' "$answer"
expect 'no component failed or was left out' 'none' "$(grep -qE '^  (failed|skipped|waiting)' <<<"$answer" && echo "$answer" || echo none)"

answer="$(tc update wp plugin tcbroken/tcbroken.php plugin tcmajor/tcmajor.php)"
expect 'a package that cannot be had is left out' 'skipped  plugin tcbroken' "$answer"
expect 'and the next one follows' 'done  plugin tcmajor' "$answer"

prepare
tc check wp >/dev/null
answer="$(tc update wp plugin tcfatal/tcfatal.php plugin tcpatch/tcpatch.php)"
expect 'an update that takes the site down fails the run' 'failed  plugin tcfatal' "$answer"
expect 'the check says why' 'check after the update failed' "$answer"
expect 'nothing after it is updated' 'skipped  plugin tcpatch' "$answer"
expect 'the mail went out' 'ThreadCare: an update failed' "$(curl -s http://localhost:8701/api/v1/messages)"
expect 'the site is blocked' 'not been ticked off' "$(tc update wp plugin tcpatch/tcpatch.php)"
run="$(tc runs wp | awk '$2 == "failed" { print $1; exit }')"
wp plugin deactivate tcfatal --skip-plugins=tcfatal >/dev/null 2>&1
tc tick wp "$run" >/dev/null
expect 'ticked off, it is updated again' 'done  plugin tcpatch' "$(tc update wp plugin tcpatch/tcpatch.php)"
setting report

label=joomla5
service=joomla5
setting_joomla() {
    dc exec -T -u www-data joomla5 php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("UPDATE {$c->dbprefix}extensions SET params = \x27{\"pairing\":1,\"allows\":\"" . $argv[1] . "\"}\x27 WHERE element = \x27threadcare\x27");' "$1" </dev/null
}
dc cp tests/stack/fixtures/joomla-dummies.php joomla5:/tmp/dummies.php >/dev/null 2>&1
dc exec -T joomla5 chmod a+r /tmp/dummies.php </dev/null
dc exec -T -u www-data joomla5 php /tmp/dummies.php 8710 </dev/null
for name in tcpatch tcbroken tctemplate; do
    dc exec -T -u www-data joomla5 php /var/www/html/cli/joomla.php extension:install --path="/tmp/$name.zip" </dev/null >/dev/null
done
dc exec -T -u www-data joomla5 php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
    $d->query("DELETE FROM {$c->dbprefix}updates WHERE element LIKE \x27tc%\x27");
    $d->query("UPDATE {$c->dbprefix}update_sites SET last_check_timestamp = 0 WHERE name LIKE \x27tc%\x27");' </dev/null
setting_joomla small
tc site add joomla --pairing-file=.cache/stack/joomla5.pairing >/dev/null
tc site set joomla backup none >/dev/null
answer="$(tc update joomla extension plugin:content:tcpatch:0 extension plugin:content:tcbroken:0 theme template::tctemplate:0)"
expect 'a run on Joomla' ' done' "$answer"
expect 'the extension is updated' 'done  extension plugin:content:tcpatch:0' "$answer"
expect 'the template too' 'done  theme template::tctemplate:0' "$answer"
expect 'the missing package is left out' 'skipped  extension plugin:content:tcbroken:0' "$answer"
setting_joomla report
[ "$failed" = 0 ] || die 'A run did not do what it should'
