#!/usr/bin/env bash
# Sites in every state for the development instance (http://localhost:8700), to look at the web interface. Run the seed and
# pair scripts once before. Idempotent: run it again to get the states back.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

log "Starting the test sites, the web interface and Mailpit"
dc up -d --wait db >/dev/null
dc up -d joomla5 joomla6 joomlafloor wordpress7 wordpress6 wordpressfloor web mailpit >/dev/null
for port in 8710 8711 8712 8720 8721 8722 8700; do
    wait_until 120 "port $port" curl --silent --output /dev/null "http://localhost:$port/"
done

# as the user of the web server, which has to read and write what is made here
dc run --rm -T --no-deps --user 33:33 -e THREADCARE_DATA=/web-data tools php tests/stack/demo.php
log "Done: http://localhost:8700 (mails: http://localhost:8701)"
