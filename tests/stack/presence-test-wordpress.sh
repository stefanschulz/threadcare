#!/usr/bin/env bash
# Who is at work on the WordPress test sites (stage 9): editors and administrators, by the pages they load, the heartbeat of
# a focused window and the lock of a post. Run seed-wordpress.sh and pair-wordpress.sh first. Can be run again at any time.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/$service" "$@" </dev/null | tr -d '\r'; }
jar=.cache/stack/presence.jar
password="tc-$RANDOM$RANDOM$RANDOM"

browse() { curl -s -o /dev/null -b "$jar" -c "$jar" "$@"; }
# login <user>: a fresh browser, logged in, no page loaded yet
login() {
    rm -f "$jar"
    browse -b 'wordpress_test_cookie=WP%20Cookie%20check' --data-urlencode "log=$1" --data-urlencode "pwd=$password" \
        -d testcookie=1 "$base/wp-login.php"
    grep -q wordpress_logged_in "$jar" || die "$1 could not log in to $service"
}
heartbeat() { browse -d action=heartbeat -d "has_focus=$1" "$base/wp-admin/admin-ajax.php"; }
# age <seconds>: as if the editor had been seen that long ago
age() { wp eval 'update_user_meta(get_user_by("login", "tced")->ID, "threadcare_seen", time() - '"$1"');' >/dev/null; }
nobody() { wp eval 'delete_metadata("user", 0, "threadcare_seen", "", true); delete_metadata("post", 0, "_edit_lock", "", true);' >/dev/null; }

for pair in "wordpress7 8720" "wordpress6 8721" "wordpressfloor 8722"; do
    read -r service port <<<"$pair"
    label="$service"
    base="http://localhost:$port"
    for user in "tced editor" "tcsub subscriber"; do
        read -r name role <<<"$user"
        wp user get "$name" --field=ID >/dev/null 2>&1 || wp user create "$name" "$name@example.com" --role="$role" >/dev/null
        wp user update "$name" --user_pass="$password" --skip-email >/dev/null
    done
    nobody
    expect 'nobody to begin with' '"active":0' "$(probe presence)"

    login tcsub
    browse "$base/" && browse "$base/wp-admin/profile.php"
    expect 'a subscriber does not count' '"active":0' "$(probe presence)"

    login tced
    browse "$base/wp-admin/"
    expect 'an editor in the backend counts' '"active":1' "$(probe presence)"
    expect 'the same in the backend of ThreadCare' '"active":1' "$(backend presence)"

    age 1000
    expect 'not after a quarter of an hour' '"active":0' "$(probe presence)"
    heartbeat false
    expect 'an unused tab does not count' '"active":0' "$(probe presence)"
    browse -d action=something-else "$base/wp-admin/admin-ajax.php"
    expect 'nor another request in the background' '"active":0' "$(probe presence)"
    heartbeat true
    expect 'a focused window counts' '"active":1' "$(probe presence)"

    nobody
    browse "$base/"
    expect 'an editor in the front counts' '"active":1' "$(probe presence)"
    logout="$(curl -s -b "$jar" "$base/wp-login.php?action=logout" | grep -o 'href="[^"]*action=logout[^"]*"' | head -1 | cut -d'"' -f2)"
    # not "//&amp;/&": bash 5.2 reads that & as what was matched
    logout="${logout//amp;/}"
    browse "$base/wp-login.php?${logout#*\?}"
    expect 'who logged out does not' '"active":0' "$(probe presence)"

    lock() { wp eval 'update_post_meta(1, "_edit_lock", (time() - '"$1"') . ":" . get_user_by("login", "tced")->ID);' >/dev/null; }
    lock 0
    expect 'an open post counts' '"active":1' "$(probe presence)"
    lock 200
    expect 'a post left open long ago does not' '"active":0' "$(probe presence)"
    nobody
    rm -f "$jar"
    expect 'the front page still answers' '200' "$(curl -s -o /dev/null -w '%{http_code}' "$base/")"
done
[ "$failed" = 0 ] || die 'The presence is not what it should be'
