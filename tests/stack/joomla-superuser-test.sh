#!/usr/bin/env bash
# Only a Super User may see the pairing string of the Joomla connector and change its settings: builds the connector from the
# working tree, installs it in the Joomla test sites and tries it through their backends, as an Administrator and as a Super User.
# Run seed-joomla.sh first. Other sites: joomla-superuser-test.sh joomla6
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

services=("$@")
[ ${#services[@]} -gt 0 ] || services=(joomla5 joomla6 joomlafloor)

dc up -d --wait db "${services[@]}" >/dev/null 2>&1 || die "The test sites did not start"
archive="$(dc run --rm -T --no-deps tools php tools/build-connector.php joomla </dev/null | tr -d '\r' | tail -1)"

failed=0
for service in "${services[@]}"; do
    log "$service"
    dc cp ".${archive#/app}" "$service:/tmp/connector.zip" >/dev/null 2>&1
    dc cp tests/stack/joomla-superuser-inside.php "$service:/tmp/superuser.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/connector.zip /tmp/superuser.php </dev/null
    dc exec -T -u www-data "$service" php /var/www/html/cli/joomla.php extension:install --path=/tmp/connector.zip </dev/null >/dev/null \
        || die "The connector could not be installed in $service"
    dc exec -T -u www-data "$service" php /tmp/superuser.php </dev/null || failed=1
done

[ "$failed" -eq 0 ] || die "At least one check failed"
log "Only a Super User gets at the pairing"
