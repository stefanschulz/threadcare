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

# rules <open|closed> <never|only> <component id>...: rules on (minor too), no waiting time. The window is open all day or
# on no day at all. "never" sets the listed components to never and leaves the others to the rules by their kind; "only"
# sets every other pending component to never.
rules() {
    dc run --rm -T --no-deps tools php -r 'require "/app/vendor/autoload.php";
        $store = new ThreadCare\Site\SiteStore("/app/" . $argv[1]);
        $listed = array_slice($argv, 4);
        $never = [];
        foreach ($store->reading("wp")->inventory->components as $c) {
            if ($c->offered !== null && in_array($c->id, $listed, true) === ($argv[3] === "never")) {
                $never["$c->kind $c->id"] = ThreadCare\Rules\Mode::Never;
            }
        }
        $store->saveRules("wp", new ThreadCare\Rules\Rules(true, true, 0, $never));
        $window = new ThreadCare\Rules\Window($argv[2] === "open" ? [1, 2, 3, 4, 5, 6, 7] : [], "00:00", "00:00");
        (new ThreadCare\Rules\TimingStore("/app/" . $argv[1]))->save(new ThreadCare\Rules\Timing("UTC", $window));' \
        "$data" "$@" </dev/null 2>&1 | grep -vE '^ Container' || true
}
version() { wp plugin get "$1" --field=version 2>/dev/null | tail -1; }
# calls the cron address until no run is going any more; prints the answers
cron() {
    dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c 'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1
        for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
            php -r "echo file_get_contents(\"http://127.0.0.1:8000$1\");"
            php bin/threadcare runs wp | grep -q " running " || break
            sleep 2
        done' sh "$path" </dev/null 2>&1 | grep -vE '^ Container' || true
}

# outside the window nothing starts, whatever is pending
rules closed never tcbroken/tcbroken.php tcfatal/tcfatal.php
expect 'outside its window nothing starts' 'none' "$(grep -q 'updates started' <<<"$(cron)" && echo started || echo none)"
expect 'and nothing is installed' '1.0.0' "$(version tcpatch)"

# somebody at work (stage 9): an open post holds the run back. Who was seen by another test does not count here.
wp eval 'delete_metadata("user", 0, "threadcare_seen", "", true); update_post_meta(1, "_edit_lock", time() . ":1");' >/dev/null
rules open never tcbroken/tcbroken.php tcfatal/tcfatal.php
expect 'while somebody is at work nothing starts' 'none' "$(grep -q 'updates started' <<<"$(cron)" && echo started || echo none)"
expect 'and the activity says why' '"event":"run.held"' "$(cat "$data/activity.log" 2>/dev/null)"
wp eval 'delete_metadata("post", 0, "_edit_lock", "", true);' >/dev/null

# inside it: patch and minor by their kind, the major update waits by its kind, "never" stays
answer="$(cron)"
expect 'the cron address starts a run' 'updates started 1' "$answer"
history="$(tc runs wp)"
expect 'and finishes it' ' done ' "$history"
expect 'the history says the run was automatic' 'automatically' "$history"
expect 'after a backup' 'backup ' "$history"
expect 'the patch is installed' '1.0.1' "$(version tcpatch)"
expect 'the minor update is installed' '1.1.0' "$(version tcminor)"
expect 'the major update waits' '1.0.0' "$(version tcmajor)"
expect 'what is set to never stays' '1.0.0 1.0.0' "$(version tcbroken) $(version tcfatal)"
expect 'no second run the same day' 'none' "$(grep -q 'updates started' <<<"$(cron)" && echo started || echo none)"
log="$(cat "$data/activity.log" 2>/dev/null)"
expect 'the activity says the rules started it' '"event":"run.start","user":"rules"' "$log"
expect 'and that a backup was made' '"event":"backup.done"' "$log"
expect 'and that the run is done' '"event":"run.done"' "$log"
# tc-backend-only (pair-wordpress.sh) offers an update without a package, like a paid plugin without a licence: the
# rules do not take it (stage 7)
expect 'there is an offer without a package' 'without package' "$(tc site list)"
expect 'and the run does not take it' 'left' "$(grep -q 'tc-backend-only' "$data"/runs/wp/*.json && echo taken || echo left)"

# the next day: the history is this test's own
rm -rf "$data/runs/wp"
tc check wp >/dev/null
rules open only tcfatal/tcfatal.php
answer="$(cron)"
expect 'a run with an update that takes the site down' 'updates started 1' "$answer"
expect 'fails' ' failed ' "$(tc runs wp)"
expect 'and the history says it was automatic' 'failed automatically' "$(tc runs wp)"
expect 'and sends the mail' 'ThreadCare: an update failed' "$(curl -s http://localhost:8701/api/v1/messages)"
expect 'the activity has the failed run' '"event":"run.failed"' "$(cat "$data/activity.log" 2>/dev/null)"

wp plugin deactivate tcfatal --skip-plugins=tcfatal >/dev/null 2>&1
setting report
[ "$failed" = 0 ] || die 'The rules did not do what they should'
