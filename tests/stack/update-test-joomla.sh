#!/usr/bin/env bash
# Updates of extensions and templates on the Joomla test sites, under each setting of the site. Run seed-joomla.sh and
# pair-joomla.sh first. Makes its own extensions anew, so it can be run again at any time.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

failed=0
for pair in "joomla5 8710" "joomla6 8711" "joomlafloor 8712"; do
    read -r service port <<<"$pair"
    site() { dc exec -T -u www-data "$service" "$@" </dev/null; }
    # setting <report|small|everything>: what the administrator chooses in the plugin
    setting() {
        site php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
            $d->query("UPDATE {$c->dbprefix}extensions SET params = \x27{\"pairing\":1,\"allows\":\"" . $argv[1] . "\"}\x27 WHERE element = \x27threadcare\x27");' "$1"
    }
    probe() { dc run --rm -T --no-deps tools php tests/stack/update-probe.php "$service" "$@" </dev/null 2>/dev/null | tail -1; }
    # expect <what> <text in the answer> <answer>
    expect() {
        if [[ "$3" == *"$2"* ]]; then
            echo "ok    $service: $1"
        else
            echo "FAIL  $service: $1: $3"
            failed=1
        fi
    }
    id() { echo "test-$(date +%s%N)-$1"; }

    dc cp tests/stack/fixtures/joomla-dummies.php "$service:/tmp/dummies.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/dummies.php </dev/null
    site php /tmp/dummies.php "$port"
    for name in tcpatch tcmajor tcbroken tctemplate tckey; do
        site php /var/www/html/cli/joomla.php extension:install --path="/tmp/$name.zip" >/dev/null
    done
    # forget what was looked up, so that the search is made again now
    site php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("DELETE FROM {$c->dbprefix}updates WHERE element LIKE \x27tc%\x27");
        $d->query("UPDATE {$c->dbprefix}update_sites SET last_check_timestamp = 0 WHERE name LIKE \x27tc%\x27");
        $d->query("UPDATE {$c->dbprefix}update_sites SET extra_query = \x27\x27 WHERE name = \x27tckey\x27");'

    patch=(extension plugin:content:tcpatch:0 1.0.0 1.0.1)
    major=(extension plugin:content:tcmajor:0 1.0.0 2.0.0)
    broken=(extension plugin:content:tcbroken:0 1.0.0 1.0.1)
    template=(theme template::tctemplate:0 1.0.0 1.0.1)

    setting report
    # tckey takes a download key; what the inventory says about it, as JSON
    keyed() { probe inventory | grep -o '{"kind":"extension","id":"plugin:content:tckey:0"[^}]*}' || true; }
    expect 'the site can be read while updates are offered' '"components"' "$(probe inventory)"
    expect 'an extension without its download key is marked' '"obtainable":false' "$(keyed)"
    site php -r 'require "/var/www/html/configuration.php"; $c = new JConfig(); $d = new mysqli($c->host, $c->user, $c->password, $c->db);
        $d->query("UPDATE {$c->dbprefix}update_sites SET extra_query = \x27dlid=abc\x27 WHERE name = \x27tckey\x27");'
    expect 'and with a key it is not' '"offered":"1.0.1","enabled":false}' "$(keyed)"
    expect 'the inventory says the setting' '"allows":"report"' "$(probe inventory)"
    expect 'an extension named by a language key is named in words' '"name":"System - ThreadCare' "$(probe inventory)"
    expect 'report only refuses' '"state":"refused"' "$(probe update "$(id a)" "${patch[@]}")"

    setting small
    job="$(id b)"
    expect 'small updates a patch' '"state":"done"' "$(probe update "$job" "${patch[@]}")"
    expect 'the job can be asked about' '"version":"1.0.1"' "$(probe status "$job")"
    expect 'the same job runs once' '"state":"done"' "$(probe update "$job" "${patch[@]}")"
    expect 'an offer that is gone is refused' '"state":"refused"' "$(probe update "$(id c)" "${patch[@]}")"
    expect 'small refuses a major update' '"state":"refused"' "$(probe update "$(id d)" "${major[@]}")"
    expect 'small updates a template' '"state":"done"' "$(probe update "$(id e)" "${template[@]}")"
    expect 'a missing package fails and changes nothing' '"state":"failed"' "$(probe update "$(id f)" "${broken[@]}")"
    expect 'the core is not updated yet' '"state":"refused"' "$(probe update "$(id g)" core joomla 0 0)"

    setting everything
    expect 'everything updates a major version' '"version":"2.0.0"' "$(probe update "$(id h)" "${major[@]}")"
    expect 'an unknown job is refused' '"state":"refused"' "$(probe status "$(id i)")"

    setting report
    expect 'the front page still answers' '200' "$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$port/")"
done
[ "$failed" = 0 ] || die 'Some updates did not do what they should'
