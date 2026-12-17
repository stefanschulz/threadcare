#!/usr/bin/env bash
# Stage 4 on a fresh host (docs/PHASE4.md, section 3): install 0.1.0 with the web installer, update to 0.1.1, a broken 0.1.2 is
# rolled back, the refusals, going back, the cron address in every state. Starts from an empty volume and removes it at the end.
#
#   bash tests/stack/fresh-test.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
export MSYS_NO_PATHCONV=1
compose=(docker compose -f .docker/docker-compose.yml --profile tools --profile fresh)

clean() {
    "${compose[@]}" rm -sf fresh >/dev/null 2>&1 || true
    docker volume rm threadcare-dev_fresh_www >/dev/null 2>&1 || true
}
clean
trap clean EXIT

"${compose[@]}" up -d fresh
for _ in $(seq 30); do
    "${compose[@]}" exec -T fresh sh -c 'test -d /var/www/html && apache2ctl -t' >/dev/null 2>&1 && break
    sleep 1
done
"${compose[@]}" run --rm --no-deps tools php tests/stack/fresh-test.php </dev/null
