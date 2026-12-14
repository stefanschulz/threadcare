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

# the ThreadSafe of the stack: a profile of the WordPress 7 site, and a client for ThreadCare. The pairing string goes to
# .cache/stack/threadsafe.tsc (not *.pairing: those are sites)
threadsafe_wordpress7() {
    ts() { dc --profile threadsafe exec -T -w /app threadsafe "$@" </dev/null; }
    dc --profile threadsafe up -d --build threadsafe >/dev/null 2>&1
    ts sh -c 'echo threadcare > /tmp/db'
    ts php bin/threadsafe profile show wp7 >/dev/null 2>&1 || ts php bin/threadsafe profile add wp7 --type=wordpress --path=/srv/site \
    --storage=/srv/data/storage/wp7 --db-host=db --db-name=wp7 --db-user=root --db-password-file=/tmp/db >/dev/null
    ts php bin/threadsafe api client remove threadcare >/dev/null 2>&1 || true
    mkdir -p .cache/stack
    ts php bin/threadsafe api client add threadcare --profile=wp7 --url=http://threadsafe/ | grep -o 'tsc1:[A-Za-z0-9_-]*' > .cache/stack/threadsafe.tsc
}
