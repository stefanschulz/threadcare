#!/usr/bin/env bash
# Starts the Joomla test sites (5.4 on port 8710, 6 on port 8711, 5.2 on PHP 8.1 on port 8712). The images install Joomla themselves on the first start.
# Idempotent.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "Starting the database and the Joomla sites"
start_db joomla5 joomla6 joomlafloor
dc up -d joomla5 joomla6 joomlafloor >/dev/null

for site in joomla5:8710 joomla6:8711 joomlafloor:8712; do
    service="${site%:*}" port="${site#*:}"
    wait_until 240 "the installation of $service" dc exec -T "$service" test -f /var/www/html/configuration.php
    wait_until 120 "the front page of $service" curl --fail --silent --output /dev/null "http://localhost:$port/"
    log "$service is up at http://localhost:$port/"
done
