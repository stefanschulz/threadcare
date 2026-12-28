#!/usr/bin/env bash
# Who is at work on the Joomla test sites (stage 9): people who may use the backend or write content, by Joomla's session
# table. Run seed-joomla.sh and pair-joomla.sh first. Other sites: presence-test-joomla.sh joomla6
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

services=("$@")
[ ${#services[@]} -gt 0 ] || services=(joomla5 joomla6 joomlafloor)

dc up -d --wait db "${services[@]}" >/dev/null 2>&1 || die "The test sites did not start"
failed=0
for service in "${services[@]}"; do
    log "$service"
    dc cp tests/stack/presence-joomla-inside.php "$service:/tmp/presence.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/presence.php </dev/null
    dc exec -T -u www-data "$service" php /tmp/presence.php </dev/null || failed=1
done

[ "$failed" -eq 0 ] || die "The presence is not what it should be"
log "The presence is what it should be"
