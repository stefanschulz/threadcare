#!/usr/bin/env bash
# The proof of stage 5 (docs/PHASE5.md 1 and 4): a real Chrome or Edge with a virtual authenticator adds a passkey, logs in
# with it and removes it, on a new instance with a data directory of its own under .cache/stack/. ThreadCare runs in the
# tools container, the browser and node (22 or newer) on the host: localhost is a secure page for the browser.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

port="${PASSKEY_PORT:-8788}"
data=".cache/stack/passkeys-$(date +%s)"
name="threadcare-passkeys-$$"
# a throw-away password of a throw-away instance
password='correct horse battery'
mkdir -p "$data"
trap 'docker rm -f "$name" >/dev/null 2>&1' EXIT
printf '%s\n' "$password" | dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools php bin/threadcare admin password || exit 1
dc run -d --rm --no-deps --name "$name" -p "127.0.0.1:$port:8000" -e THREADCARE_DATA="/app/$data" tools php -S 0.0.0.0:8000 -t public >/dev/null || exit 1
for _ in $(seq 1 50); do curl -s -o /dev/null "http://localhost:$port/" && break; sleep 0.2; done

node tests/stack/passkey-browser.mjs "--url=http://localhost:$port" "--password=$password"
