#!/usr/bin/env bash
# Builds the Joomla connector, installs it in the Joomla test sites and writes their pairing strings to .cache/stack/.
# The integration tests read them there. Run seed-joomla.sh first. Idempotent.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

mkdir -p .cache/stack
archive="$(dc run --rm -T --no-deps tools php tools/build-connector.php joomla | tr -d '\r' | tail -1)"

for service in joomla5 joomla6 joomlafloor; do
    dc cp ".${archive#/app}" "$service:/tmp/connector.zip" >/dev/null 2>&1
    dc cp tests/stack/pair-joomla-inside.php "$service:/tmp/pair.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/connector.zip /tmp/pair.php
    dc exec -T -u www-data "$service" php /var/www/html/cli/joomla.php extension:install --path=/tmp/connector.zip >/dev/null \
        || die "The connector could not be installed in $service"
    # inside the stack the site goes by the name of its service
    dc exec -T -u www-data "$service" php /tmp/pair.php "http://$service/index.php?threadcare=1" > ".cache/stack/$service.pairing"
    log "$service is paired"
done
