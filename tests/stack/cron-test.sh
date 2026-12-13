#!/usr/bin/env bash
# The cron address on a host with 5 s and 64 MB: from an empty data directory, calls of the address alone read all paired
# test sites. Run the seed and pair scripts first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

sites=()
for file in .cache/stack/*.pairing; do
    # the sites of the core update tests are gone again
    [[ "$file" == *core.pairing ]] && continue
    [ -f "$file" ] && sites+=("$(basename "$file" .pairing)")
done
[ "${#sites[@]}" -gt 0 ] || die "No site is paired (tests/stack/pair-*.sh)"

dc up -d web-small >/dev/null
# the same user as the web server, so that both can write the data
dc run --rm -T --no-deps --user root tools sh -c 'rm -rf /cron-data/* && chown 33:33 /cron-data'
tc() { dc run --rm -T --no-deps --user 33:33 -e THREADCARE_DATA=/cron-data tools php bin/threadcare "$@"; }

# added directly, without the read that "site add" does: reading is left to the cron address
dc run --rm -T --no-deps --user 33:33 tools php -r '
    require "vendor/autoload.php";
    $store = new ThreadCare\Site\SiteStore("/cron-data");
    foreach (array_slice($argv, 1) as $name) {
        $pairing = ThreadCare\Protocol\Pairing::decode(file_get_contents(".cache/stack/$name.pairing"));
        $store->save(new ThreadCare\Site\Site($name, $name, $pairing["url"], $pairing["secret"]));
    }' -- "${sites[@]}"

path="$(tc cron | tr -d '\r' | grep -o '/cron/[a-f0-9]*')"
url="http://localhost:${WEB_SMALL_PORT:-8702}"
wait_until 30 "web-small" curl --fail --silent --output /dev/null "$url/"
status="$(curl --silent --output /dev/null --write-out '%{http_code}' "$url/cron/$(printf '0%.0s' {1..64})")"
[ "$status" = 404 ] || die "A wrong secret was answered with $status"

for i in $(seq 1 "${#sites[@]}"); do
    answer="$(curl --fail --silent --max-time 30 "$url$path")" || die "Call $i failed"
    log "call $i: $answer"
    case "$answer" in *"left 0") break ;; esac
done

list="$(tc site list | tr -d '\r')"
printf '%s\n' "$list"
[ "$(printf '%s\n' "$list" | grep -c ' fresh ')" = "${#sites[@]}" ] || die "Not every site was read"
log "The cron address read all ${#sites[@]} sites"
