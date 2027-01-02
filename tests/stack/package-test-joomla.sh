#!/usr/bin/env bash
# The parts of a package (stage 10): the connector names the package each came with. Installs a package of its own on the
# Joomla test sites and removes it again. Run seed-joomla.sh and pair-joomla.sh first. Other sites: package-test-joomla.sh joomla6
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

services=("$@")
[ ${#services[@]} -gt 0 ] || services=(joomla5 joomla6 joomlafloor)

dc up -d --wait db "${services[@]}" >/dev/null 2>&1 || die "The test sites did not start"
failed=0
expect() {
    if grep -qE "$2" <<<"$3"; then
        echo "ok    $service: $1"
    else
        echo "FAIL  $service: $1"
        failed=1
    fi
}
for service in "${services[@]}"; do
    site() { dc exec -T -u www-data "$service" "$@" </dev/null; }
    dc cp tests/stack/fixtures/joomla-package.php "$service:/tmp/package.php" >/dev/null 2>&1
    dc exec -T "$service" chmod a+r /tmp/package.php </dev/null
    site php /tmp/package.php build
    site php /var/www/html/cli/joomla.php extension:install --path=/tmp/tcbundle.zip >/dev/null || die "The package could not be installed in $service"

    inventory="$(dc run --rm -T --no-deps tools php tests/stack/update-probe.php "$service" inventory </dev/null 2>/dev/null | tail -1)"
    expect 'the component names its package' '"id":"component::com_tcbundle:1"[^}]*"package":"package::pkg_tcbundle:0"' "$inventory"
    expect 'so does the plugin' '"id":"plugin:content:tcbundle:0"[^}]*"package":"package::pkg_tcbundle:0"' "$inventory"
    # the package is listed itself, and came with none
    expect 'the package has none' '"id":"package::pkg_tcbundle:0"[^}]*"enabled":(true|false)}' "$inventory"

    site php /var/www/html/cli/joomla.php extension:remove "$(site php /tmp/package.php id)" --no-interaction >/dev/null
done
[ "$failed" = 0 ] || die 'The packages are not as they should be'
