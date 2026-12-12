#!/usr/bin/env bash
# THROW-AWAY (spike 2). Usage: run.sh install|<task> <service> <port> [query]
source "$(dirname "${BASH_SOURCE[0]}")/../../../tests/stack/lib.sh"

cmd="$1" service="$2" port="$3" query="${4:-}"
base="http://localhost:$port/index.php"

if [ "$cmd" = install ]; then
    dc exec -T "$service" rm -rf /tmp/spike
    dc cp tools/spikes/joomla "$service:/tmp/spike" >/dev/null
    dc exec -T "$service" chmod -R a+rX /tmp/spike
    # the limits of an ordinary shared host
    dc exec -T "$service" sh -c 'printf "max_execution_time=30\nmemory_limit=128M\n" > /usr/local/etc/php/conf.d/zz-spike.ini; apache2ctl -k graceful'
    dc exec -T -u www-data "$service" php /tmp/spike/make-dummy.php "$port"
    dc exec -T -u www-data "$service" php /var/www/html/cli/joomla.php extension:install --path=/tmp/tc-plugin.zip
    dc exec -T -u www-data "$service" php /var/www/html/cli/joomla.php extension:install --path=/tmp/tc-dummy.zip
    dc exec -T -u www-data "$service" php /tmp/spike/enable.php
else
    curl -s -m 600 "$base?tcspike=$cmd&key=spike$query"
    echo
fi
