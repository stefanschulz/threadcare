#!/usr/bin/env bash
# THROW-AWAY (spike 4). Usage: wordpress.sh <6|7>
source "$(dirname "${BASH_SOURCE[0]}")/../../../tests/stack/lib.sh"

n="$1" service="wordpress$1"
port=$([ "$n" = 7 ] && echo 8720 || echo 8721)
wp_run() { dc run --rm -T --no-deps --user 33:33 tools sh -c "$1" </dev/null; }
task() { curl -s -m 120 "http://localhost:$port/?tcspike=$1&key=spike${2:-}"; echo; }

tools/spikes/wordpress/run.sh setup "$n" >/dev/null 2>&1 </dev/null || true
wp_run "set -e
    p=/$service; k=/app/tools/spikes/keys
    mkdir -p \$p/spike4 && cp \$k/server.php \$p/spike4/ && rm -f \$p/spike4/requests.log
    php -r '
        foreach ([\"tckey\" => \"false\", \"tcadmin\" => \"true\"] as \$name => \$adminOnly) {
            \$code = str_replace([\"NAME\", \"!ADMINONLY\"], [\$name, \"!\" . \$adminOnly], file_get_contents(\$argv[1] . \"/plugin.php\"));
            @mkdir(\"\$argv[2]/wp-content/plugins/\$name\");
            file_put_contents(\"\$argv[2]/wp-content/plugins/\$name/\$name.php\", \$code);
            \$file = \"\$argv[2]/spike4/\$name-1.1.0.zip\";
            @unlink(\$file);
            \$zip = new PharData(\$file);
            \$zip->addFromString(\"\$name/\$name.php\", str_replace(\"Version: 1.0.0\", \"Version: 1.1.0\", \$code));
        }' \$k \$p
    wp --path=\$p plugin activate tckey tcadmin >/dev/null
"
installed() { wp_run "wp --path=/$service plugin get $1 --field=version"; }
key() { wp_run "wp --path=/$service option update tckey_key '$1' >/dev/null"; }
try() {
    echo "$service | tckey | $1 | $(task plugin '&item=tckey/tckey.php' | sed -E 's/.*("result":[^,]*).*"messages":(.*),"noise".*/\1 messages=\2/') | installed=$(installed tckey)"
}
offered() { task inventory | grep -o '"plugins":{[^}]*}' | head -1; }

# a fresh check, as after "Check again" in the backend
fresh() { wp_run "wp --path=/$service transient delete update_plugins --network >/dev/null"; task inventory >/dev/null; }
# the backend, as far as an updater asks: is_admin() is true
backend() {
    wp_run "echo '<?php define(\"WP_ADMIN\", true);' > /tmp/admin.php
        wp --path=/$service --require=/tmp/admin.php eval 'delete_site_transient(\"update_plugins\"); wp_update_plugins(); echo isset(get_site_transient(\"update_plugins\")->response[\"tcadmin/tcadmin.php\"]) ? \"offered\" : \"not offered\";'"
}

key '';      fresh; try "no key"
key wrong;   fresh; try "wrong key"
key good;    try "right key entered after the last check"
fresh;       try "right key, after a fresh check"
wp_run "wp --path=/$service option update tcadmin_key good >/dev/null"; fresh
echo "$service | tcadmin | after a check by a front request (the connector): $(offered)"
echo "$service | tcadmin | after a check in the backend ($(backend)): $(offered)"
echo "$service | tcadmin | update by a front request then: $(task plugin '&item=tcadmin/tcadmin.php' | grep -o '"result":[^,]*') installed=$(installed tcadmin)"
echo "--- requests the update server saw:"
wp_run "sort /$service/spike4/requests.log | uniq -c"
