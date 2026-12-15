#!/usr/bin/env bash
# Runs started together (docs/PHASE3C.md 2.3): one run for each of two sites, begun as the page of all updates begins
# them, and finished by the cron address alone. wordpress7 updates behind a backup by ThreadSafe, wordpress6 without
# one. Run seed-wordpress.sh and pair-wordpress.sh first; needs the ThreadSafe repository next door (THREADSAFE_DIR).
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
source tests/stack/lib-update.sh

label=together
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/$service" "$@" </dev/null; }
for service in wordpress7 wordpress6; do
    dc cp tests/stack/fixtures/wordpress-dummies.php "$service:/tmp/dummies.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/dummies.php </dev/null
    dc exec -T -u www-data "$service" php /tmp/dummies.php </dev/null
    wp plugin activate tcpatch tcminor >/dev/null 2>&1
    setting everything
done
threadsafe_wordpress7
dc up -d --wait mailpit >/dev/null 2>&1

data=".cache/stack/together-$(date +%s)"
mkdir -p "$data"
tc() { dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare "$@" </dev/null 2>&1 | grep -vE '^ Container' || true; }
tc site add wp7 --pairing-file=.cache/stack/wordpress7.pairing >/dev/null
tc site add wp6 --pairing-file=.cache/stack/wordpress6.pairing >/dev/null
tc backup add ts --pairing-file=.cache/stack/threadsafe.tsc >/dev/null
tc site set wp7 backup threadsafe:ts/wp7 >/dev/null
tc site set wp6 backup none >/dev/null
tc check wp7 >/dev/null
tc check wp6 >/dev/null
path="$(tc cron | grep -o '/cron/[a-f0-9]*' | head -1)"

# the start of the page of all updates: a run for each site, together
dc run --rm -T --no-deps tools php -r 'require "/app/vendor/autoload.php";
    $data = "/app/" . $argv[1];
    $store = new ThreadCare\Site\SiteStore($data);
    $transport = new ThreadCare\Remote\StreamTransport(60);
    $runner = new ThreadCare\Updating\Runner($store, new ThreadCare\Updating\RunStore($data), $transport,
        new ThreadCare\Updating\SiteCheck($transport), new ThreadCare\Updating\Backups($data, $transport));
    foreach (["wp7", "wp6"] as $id) {
        $runner->create($store->find($id), ["plugin tcpatch/tcpatch.php", "plugin tcminor/tcminor.php"], time(), together: true);
    }' "$data" </dev/null 2>&1 | grep -vE '^ Container' || true
expect 'a run is going on each site' 'running running' "$(tc runs wp7 | grep -o 'running' | head -1) $(tc runs wp6 | grep -o 'running' | head -1)"

# nobody steps them: the cron address alone
dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c 'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1
    for i in $(seq 1 40); do
        php -r "echo file_get_contents(\"http://127.0.0.1:8000$1\");" >/dev/null
        php bin/threadcare runs wp7 | grep -q " running" || { php bin/threadcare runs wp6 | grep -q " running" || break; }
        sleep 2
    done' sh "$path" </dev/null >/dev/null 2>&1

for site in wp7 wp6; do
    history="$(tc runs $site)"
    expect "$site: the run is done" ' done' "$history"
    expect "$site: the history says it was started together" 'started together' "$history"
done
expect 'wordpress7: behind a backup' 'backup ' "$(tc runs wp7)"
service=wordpress7; expect 'wordpress7: the patch is installed' '1.0.1' "$(wp plugin get tcpatch --field=version 2>/dev/null | tail -1)"
service=wordpress6; expect 'wordpress6: the minor update is installed' '1.1.0' "$(wp plugin get tcminor --field=version 2>/dev/null | tail -1)"

[ "$failed" = 0 ] || die 'Runs started together did not finish by themselves'
