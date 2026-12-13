#!/usr/bin/env bash
# Builds the WordPress connector, installs it in the WordPress test sites and writes their pairing strings to .cache/stack/.
# The integration tests read them there. Run seed-wordpress.sh first. Idempotent.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

mkdir -p .cache/stack
archive="$(dc run --rm -T --no-deps tools php tools/build-connector.php wordpress | tr -d '\r' | tail -1)"

for service in wordpress7 wordpress6 wordpressfloor; do
    wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path="/$service" "$@"; }
    wp plugin install "$archive" --force --activate >/dev/null || die "The connector could not be installed in $service"
    # an updater that is there only in the backend, to prove that the connector sees it there
    dc run --rm -T --no-deps --user 33:33 tools cp /app/tests/stack/fixtures/tc-backend-only.php "/$service/wp-content/plugins/"
    wp plugin activate tc-backend-only >/dev/null
    # inside the stack the site goes by the name of its service
    wp eval 'add_option("threadcare_secret", ThreadCare\Protocol\Pairing::secret(), "", "no");
        echo ThreadCare\Protocol\Pairing::encode("http://'"$service"'/?threadcare=1", get_option("threadcare_secret")), "\n";' \
        > ".cache/stack/$service.pairing"
    log "$service is paired"
done
