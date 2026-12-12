#!/usr/bin/env bash
# THROW-AWAY (spike 5): interrupts a core update (6.2.0 to 6.2.2) on the fresh test site joomla6.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

spike="bash tools/spikes/joomla/run.sh"
dc up -d joomla6 >/dev/null 2>&1
$spike install joomla6 8711 >/dev/null 2>&1
dc cp tools/spikes/joomla/core-client.php joomla6:/tmp/core-client.php >/dev/null 2>&1
snapshot joomla6 joomla6

update() { dc exec -T joomla6 php /tmp/core-client.php 8711 2>&1 | head -c 700 || true; echo; }

state() {
    for u in / /administrator/; do printf '  %s %s' "$u" "$(curl -s -m 30 -o /dev/null -w '%{http_code}' "http://localhost:8711$u")"; done
    echo
    dc exec -T joomla6 sh -c 'cd /var/www/html; echo "  Version.php: $(grep -E "const (MINOR|PATCH)_VERSION" libraries/src/Version.php | grep -o "[0-9]*;" | tr -d "\n")"
        ls -d administrator/components/com_joomlaupdate/update.php tmp/*.zip 2>/dev/null | sed "s/^/  has: /"'
    dc exec -T joomla6 sh -c 'cd /var/www/html; echo "  files changed since the kill watcher started: $(find libraries includes layouts components -type f -cnewer /tmp/mark 2>/dev/null | wc -l)"'
    echo "  inventory: $($spike inventory joomla6 8711 | grep -oE '"joomla":"[^"]*"|"error":"[^}]{0,150}|^<!DOCTYPE.*' | head -2)"
}

for delay in 0 0.4 0.9; do
    echo "=== extraction, kill $delay s after the first changed file"
    restore joomla6 joomla6
    killer joomla6 "$delay" libraries includes layouts components &
    sleep 1
    update
    wait
    state
    echo "  retry: $(update)"
    state
done

echo "=== memory limit of 64 MB"
restore joomla6 joomla6
dc exec -T joomla6 sh -c 'sed -i s/128M/64M/ /usr/local/etc/php/conf.d/zz-spike.ini; apache2ctl -k graceful' 2>/dev/null
sleep 2
update
state
dc exec -T joomla6 sh -c 'sed -i s/64M/128M/ /usr/local/etc/php/conf.d/zz-spike.ini; apache2ctl -k graceful' 2>/dev/null

restore joomla6 joomla6
