#!/usr/bin/env bash
# THROW-AWAY (spike 3). Usage: run.sh setup <6|7>  |  run.sh <task> <6|7> [item]
source "$(dirname "${BASH_SOURCE[0]}")/../../../tests/stack/lib.sh"

cmd="$1" n="$2" item="${3:-}"
service="wordpress$n"
port=$([ "$n" = 7 ] && echo 8720 || echo 8721)

wp_run() {
    dc run --rm -T --no-deps --user 33:33 tools sh -c "$1"
}

if [ "$cmd" = setup ]; then
    # the limits of an ordinary shared host
    dc exec -T "$service" sh -c 'printf "max_execution_time=30\nmemory_limit=128M\n" > /usr/local/etc/php/conf.d/zz-spike.ini; apache2ctl -k graceful'
    theme=$([ "$n" = 7 ] && echo twentytwentyfive || echo twentytwentyfour)
    wp_run "set -e
        p=/$service
        mkdir -p \$p/wp-content/plugins/tcspike && cp /app/tools/spikes/wordpress/tcspike.php \$p/wp-content/plugins/tcspike/
        wp --path=\$p plugin activate tcspike akismet
        wp --path=\$p theme install $theme --version=1.0 --force --activate
        wp --path=\$p language core install de_DE
        wp --path=\$p language plugin install akismet de_DE
        # make the German translations look old, so that WordPress offers them again
        find \$p/wp-content/languages -name '*de_DE*.po' -exec sed -i 's/PO-Revision-Date: [0-9]\\{4\\}/PO-Revision-Date: 2000/' {} +
    "
else
    curl -s -m 600 "http://localhost:$port/?tcspike=$cmd&key=spike&item=$item"
    echo
fi
