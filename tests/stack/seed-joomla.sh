#!/usr/bin/env bash
# Starts the Joomla test sites (5.4 on port 8710, 6 on port 8711). The images install Joomla themselves on the first start.
# Idempotent.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "Starting the database and the two Joomla sites"
start_db joomla5 joomla6
dc up -d joomla5 joomla6 >/dev/null

for site in joomla5:8710 joomla6:8711; do
    service="${site%:*}" port="${site#*:}"
    wait_until 240 "the installation of $service" dc exec -T "$service" test -f /var/www/html/configuration.php
    wait_until 120 "the front page of $service" curl --fail --silent --output /dev/null "http://localhost:$port/"
    log "$service is up at http://localhost:$port/"
done
