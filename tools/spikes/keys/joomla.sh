#!/usr/bin/env bash
# THROW-AWAY (spike 4). Usage: joomla.sh <service> <port>
source "$(dirname "${BASH_SOURCE[0]}")/../../../tests/stack/lib.sh"

service="$1" port="$2"
site() { dc exec -T -u www-data "$service" "$@" </dev/null; }
db() { site php /tmp/spike4/db.php "$@"; }
task() { curl -s -m 120 "http://localhost:$port/index.php?tcspike=$1&key=spike${2:-}"; echo; }

tools/spikes/joomla/run.sh install "$service" "$port" >/dev/null 2>&1 </dev/null || true
dc exec -T "$service" rm -rf /tmp/spike4 </dev/null
dc cp tools/spikes/keys "$service:/tmp/spike4" >/dev/null 2>&1
dc exec -T "$service" chmod -R a+rX /tmp/spike4 </dev/null
site php /tmp/spike4/make.php "$port"
for f in tcdlid tchook tchookkey; do site php /var/www/html/cli/joomla.php extension:install --path=/tmp/$f.zip >/dev/null; done
db enable tchookkey >/dev/null
db enable tcspike >/dev/null

# try <element> <what>: search as the connector does, then update as stage 2 would
try() {
    task inventory >/dev/null
    local uid out
    uid=$(db uid "$1")
    out=$(task extupdate "&uid=$uid" | sed -E 's/.*"result":([^,]*).*"messages":(.*),"task".*/result=\1 messages=\2/')
    echo "$service | $1 | $2 | offer=$([ -n "$uid" ] && echo yes || echo no) | installed=$(db version "$1") | $out"
}

db key tcdlid '' >/dev/null;     try tcdlid "no key"
db key tcdlid wrong >/dev/null;  try tcdlid "wrong key"
# the right key is entered after the search, and the update is started without a new one
db key tcdlid wrong >/dev/null; task inventory >/dev/null; uid=$(db uid tcdlid); db key tcdlid good >/dev/null
echo "$service | tcdlid | right key entered after the search | $(task extupdate "&uid=$uid" | grep -o '"result":[^,]*') installed=$(db version tcdlid)"
db key tcdlid wrong >/dev/null; site php /var/www/html/cli/joomla.php extension:install --path=/tmp/tcdlid.zip >/dev/null
db key tcdlid good >/dev/null;    try tcdlid "right key"
try tchook "key from the vendor's installer plugin"
# the spike plugins have a fixed key: not left switched on
db disable tcspike >/dev/null; db disable tchookkey >/dev/null
echo "--- requests the update server saw:"
site sh -c 'sort /var/www/html/spike4/requests.log | uniq -c'
