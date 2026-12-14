#!/usr/bin/env bash
# The rules at work (docs/PHASE3.md 1): the cron address alone updates the WordPress 7 site behind a backup by ThreadSafe,
# leaves what has to wait, and on a failing update blocks the site and sends the mail. Run seed-wordpress.sh and
# pair-wordpress.sh first; needs the ThreadSafe repository next door (THREADSAFE_DIR) with its vendor/.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

label=wordpress7
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/wordpress7" "$@" </dev/null; }
prepare() {
    dc cp tests/stack/fixtures/wordpress-dummies.php wordpress7:/tmp/dummies.php >/dev/null 2>&1
    dc exec -T wordpress7 chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data wordpress7 php /tmp/dummies.php </dev/null
    wp plugin activate tcpatch tcfatal >/dev/null 2>&1
}
prepare
setting everything
threadsafe_wordpress7
dc up -d --wait mailpit >/dev/null 2>&1

data=".cache/stack/auto-$(date +%s)"
mkdir -p "$data"
printf '{"to":"owner@example.com","from":"threadcare@example.com","transport":"smtp","host":"mailpit","port":1025,"security":"none","summary":"weekly"}' >"$data/mail.json"
tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
tc site add wp --pairing-file=.cache/stack/wordpress7.pairing >/dev/null
tc backup add ts --pairing-file=.cache/stack/threadsafe.tsc >/dev/null
tc site set wp backup threadsafe:ts/wp7 >/dev/null
tc check wp >/dev/null
path="$(tc cron | grep -o '/cron/[a-f0-9]*' | head -1)"

# rules <component id>...: on, without waiting, all day; every other pending component is left alone
rules() {
    dc run --rm -T --no-deps tools php -r 'require "/app/vendor/autoload.php";
        $store = new ThreadCare\Site\SiteStore("/app/" . $argv[1]);
        $never = [];
        foreach ($store->reading("wp")->inventory->components as $c) {
            if ($c->offered !== null && !in_array($c->id, array_slice($argv, 2), true)) {
                $never["$c->kind $c->id"] = ThreadCare\Rules\Mode::Never;
            }
        }
        $store->saveRules("wp", new ThreadCare\Rules\Rules(true, true, 0, $never));
        (new ThreadCare\Rules\TimingStore("/app/" . $argv[1]))->save(new ThreadCare\Rules\Timing("UTC", new ThreadCare\Rules\Window(from: "00:00", to: "00:00")));' \
        "$data" "$@" </dev/null 2>&1 | grep -vE '^ Container' || true
}
# calls the cron address until no run is going any more; prints the answers
cron() {
    dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c 'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1
        for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
            php -r "echo file_get_contents(\"http://127.0.0.1:8000$1\");"
            php bin/threadcare runs wp | grep -q " running " || break
            sleep 2
        done' sh "$path" </dev/null 2>&1 | grep -vE '^ Container' || true
}

rules tcpatch/tcpatch.php tcbroken/tcbroken.php
answer="$(cron)"
expect 'the cron address starts a run' 'updates started 1' "$answer"
history="$(tc runs wp)"
expect 'and finishes it' ' done ' "$history"
listed="$(tc site show wp)"
expect 'what was not chosen waits' 'tcmajor' "$listed"
expect 'the patch is installed' 'none' "$(grep -q 'tcpatch.*1\.0\.1' <<<"$listed" && echo "$listed" || echo none)"
expect 'no second run the same day' 'none' "$(grep -q 'updates started' <<<"$(cron)" && echo started || echo none)"

# the next day: the history is this test's own
rm -rf "$data/runs/wp"
tc check wp >/dev/null
rules tcfatal/tcfatal.php
answer="$(cron)"
expect 'a run with an update that takes the site down' 'updates started 1' "$answer"
expect 'fails' ' failed ' "$(tc runs wp)"
expect 'and sends the mail' 'ThreadCare: an update failed' "$(curl -s http://localhost:8701/api/v1/messages)"

wp plugin deactivate tcfatal --skip-plugins=tcfatal >/dev/null 2>&1
setting report
[ "$failed" = 0 ] || die 'The rules did not do what they should'
