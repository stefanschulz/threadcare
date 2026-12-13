#!/usr/bin/env bash
# An update through the web pages, on the WordPress 7 test site, with a web server of its own inside the tools container
# and a new data directory under .cache/stack/: set up an account, add the site, choose, confirm, follow the run to its
# end. Run seed-wordpress.sh and pair-wordpress.sh first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

label=wordpress7
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/wordpress7" "$@" </dev/null; }
dc cp tests/stack/fixtures/wordpress-dummies.php wordpress7:/tmp/dummies.php >/dev/null 2>&1
dc exec -T wordpress7 chmod a+r /tmp/dummies.php </dev/null
dc exec -T -u www-data wordpress7 php /tmp/dummies.php </dev/null
wp plugin activate tcpatch >/dev/null 2>&1
setting small
data=".cache/stack/web-$(date +%s)"
mkdir -p "$data"
out="$(dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c \
    'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1; php tests/stack/web-run.php' </dev/null 2>&1 | grep -vE '^ Container' || true)"
printf '%s\n' "$out"
grep -q '^FAIL' <<<"$out" && failed=1
grep -q '^ok    the history lists it' <<<"$out" || failed=1
setting report
[ "$failed" = 0 ] || die 'The update through the web pages did not do what it should'
