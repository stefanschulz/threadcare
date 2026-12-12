#!/usr/bin/env bash
# THROW-AWAY (spike 5): interrupts a core update (6.9.4 to 7.2) and a plugin update on the fresh test site wordpress6.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

spike="bash tools/spikes/wordpress/run.sh"
$spike setup 6 >/dev/null 2>&1
dc up -d wordpress6 >/dev/null 2>&1
snapshot wordpress6 wp6

wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path=/wordpress6 "$@" 2>&1; }

state() {
    for u in / /wp-login.php; do printf '  %s %s' "$u" "$(curl -s -m 30 -o /dev/null -w '%{http_code}' "http://localhost:8721$u")"; done
    echo
    dc exec -T wordpress6 sh -c 'cd /var/www/html; echo "  version.php: $(grep "^\$wp_version =" wp-includes/version.php)"; ls -d .maintenance wp-content/upgrade/* wp-content/upgrade-temp-backup/*/* wp-content/plugins/akismet 2>/dev/null | sed "s/^/  has: /"'
    echo "  lock: $(wp option get core_updater.lock | head -1)"
    echo "  checksums: $(wp core verify-checksums | grep -cE '^Warning') warnings, $(wp core verify-checksums | tail -1)"
}

for delay in 0.1 1 2.5; do
    echo "=== core, kill $delay s after the first changed core file"
    restore wordpress6 wp6
    killer wordpress6 "$delay" wp-admin wp-includes &
    sleep 1
    echo "  request: $($spike core 6 7.2 | head -c 150)"
    wait
    state
    echo "  retry at once: $($spike core 6 7.2 | head -c 250)"
    echo "  retry without .maintenance and lock:"
    dc exec -T wordpress6 rm -f /var/www/html/.maintenance
    wp option delete core_updater.lock >/dev/null || true
    echo "  $($spike core 6 7.2 | head -c 250)"
    state
done

echo "=== plugin, kill during bulk_upgrade"
restore wordpress6 wp6
killer wordpress6 0 wp-content/plugins &
sleep 1
echo "  request: $($spike plugin-bulk 6 akismet/akismet.php | head -c 150)"
wait
state
echo "  akismet: $(wp plugin get akismet --fields=version,status --format=json)"

restore wordpress6 wp6
