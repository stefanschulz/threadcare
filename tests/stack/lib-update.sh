# Shared by the update tests of WordPress. The script sets service and label, and defines wp().
failed=0
probe() { dc run --rm -T --no-deps tools php tests/stack/update-probe.php "$service" "$@" </dev/null 2>/dev/null | tail -1; }
# the call in the backend, as ThreadCare makes it once it knows that address
backend() { dc run --rm -T --no-deps -e TC_BACKEND=1 tools php tests/stack/update-probe.php "$service" "$@" </dev/null 2>/dev/null | tail -1; }
expect() {
    if [[ "$3" == *"$2"* ]]; then
        echo "ok    $label: $1"
    else
        echo "FAIL  $label: $1: ${3:0:700}"
        failed=1
    fi
}
# setting <report|small|everything>: what the administrator chooses on Settings > ThreadCare
setting() { wp option update threadcare_allows "$1" >/dev/null; }
id() { echo "test-$(date +%s%N)-$1"; }
