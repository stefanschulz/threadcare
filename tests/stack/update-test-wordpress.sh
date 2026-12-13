#!/usr/bin/env bash
# Updates of a plugin, a theme and a translation on the WordPress test sites, under each setting of the site. Run
# seed-wordpress.sh and pair-wordpress.sh first. Makes its own dummies anew, so it can be run again at any time.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/$service" "$@" </dev/null; }

for pair in "wordpress7 8720" "wordpress6 8721" "wordpressfloor 8722"; do
    read -r service port <<<"$pair"
    label="$service"
    dc cp tests/stack/fixtures/wordpress-dummies.php "$service:/tmp/dummies.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data "$service" php /tmp/dummies.php </dev/null
    wp plugin activate tcpatch >/dev/null

    patch=(plugin tcpatch/tcpatch.php 1.0.0 1.0.1)
    major=(plugin tcmajor/tcmajor.php 1.0.0 2.0.0)
    broken=(plugin tcbroken/tcbroken.php 1.0.0 1.0.1)

    setting report
    expect 'the inventory says the setting' '"allows":"report"' "$(probe inventory)"
    expect 'report only refuses' '"state":"refused"' "$(backend update "$(id a)" "${patch[@]}")"

    setting small
    # first: WordPress installs pending translations by itself after any other update
    expect 'small updates a translation' '"state":"done"' "$(backend update "$(id f)" translation plugin:tcpatch:de_DE '' 1.0.0)"
    job="$(id b)"
    expect 'small updates a patch' '"state":"done"' "$(backend update "$job" "${patch[@]}")"
    expect 'the job can be asked about' '"version":"1.0.1"' "$(probe status "$job")"
    expect 'the same job runs once' '"state":"done"' "$(backend update "$job" "${patch[@]}")"
    expect 'the plugin is still active' 'active' "$(wp plugin get tcpatch --field=status)"
    expect 'an offer that is gone is refused' '"state":"refused"' "$(backend update "$(id c)" "${patch[@]}")"
    expect 'small refuses a major update' '"state":"refused"' "$(backend update "$(id d)" "${major[@]}")"
    expect 'small updates a theme' '"state":"done"' "$(backend update "$(id e)" theme tctheme 1.0.0 1.0.1)"
    expect 'a missing package fails' '"state":"failed"' "$(backend update "$(id g)" "${broken[@]}")"
    expect 'and changes nothing' '1.0.0' "$(wp plugin get tcbroken --field=version)"

    setting everything
    expect 'everything updates a major version' '"version":"2.0.0"' "$(probe update "$(id h)" "${major[@]}")"
    expect 'an unknown job is refused' '"state":"refused"' "$(probe status "$(id i)")"

    setting report
    expect 'the front page still answers' '200' "$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/")"
done
[ "$failed" = 0 ] || die 'Some updates did not do what they should'
