#!/usr/bin/env bash
# The proof of stage 8 (docs/PHASE8.md): a WordPress site with a plugin in a version that is known to be vulnerable is
# found, shown and mailed, and so is what the Joomla site has. The plugin is an empty stand-in under the name and
# version of a real one; nothing vulnerable is installed. The vulnerabilities come from the real database, so this needs
# the internet and a few minutes. Run the seed scripts and pair-wordpress.sh, pair-joomla.sh first.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

dc up -d --wait db wordpress7 joomla6 mailpit >/dev/null 2>&1

stub=/wordpress7/wp-content/plugins/contact-form-7
wp() { dc run --rm -T --no-deps --user 33:33 tools wp --path=/wordpress7 "$@"; }
tools_sh() { dc run --rm -T --no-deps --user 33:33 tools sh -c "$1" </dev/null; }
tools_sh "test ! -e $stub" || die "There already is a plugin contact-form-7 in wordpress7"
trap 'tools_sh "rm -r $stub" >/dev/null 2>&1 || true' EXIT
tools_sh "mkdir $stub && printf '%s\n' '<?php' '/*' ' * Plugin Name: Contact Form 7' ' * Version: 5.0' ' */' > $stub/wp-contact-form-7.php"
wp plugin activate contact-form-7 >/dev/null

data=".cache/stack/security-$(date +%s)"
mkdir -p "$data"
out="$(dc run --rm -T --no-deps -e THREADCARE_DATA="/app/$data" tools sh -c \
    'php -S 127.0.0.1:8000 -t public >/dev/null 2>&1 & sleep 1; php tests/stack/security-web.php' </dev/null 2>&1 | grep -vE '^ Container' || true)"
printf '%s\n' "$out"
grep -q '^FAIL' <<<"$out" && die 'Stage 8 did not do what it should'
grep -q '^ok    done' <<<"$out" || die 'The walk did not reach its end'
log 'Stage 8: found, shown, set aside and mailed'
