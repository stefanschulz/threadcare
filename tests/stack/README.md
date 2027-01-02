# The Docker test stack

Compose file: `.docker/docker-compose.yml`, project `threadcare-dev`. All ports are bound to the local machine only.

| Service | Address | Started by |
|---|---|---|
| `web` (ThreadCare, PHP 8.4) | http://localhost:8700 | `docker compose up -d` |
| `mailpit` | http://localhost:8701 (SMTP inside the stack: `mailpit:1025`) | `docker compose up -d` |
| `joomla5` (5.4, PHP 8.3) | http://localhost:8710 | `tests/stack/seed-joomla.sh` |
| `joomla6` (6, PHP 8.4) | http://localhost:8711 | `tests/stack/seed-joomla.sh` |
| `joomlafloor` (5.2, PHP 8.1) | http://localhost:8712 | `tests/stack/seed-joomla.sh` |
| `wordpress7` (7.1, PHP 8.4) | http://localhost:8720 | `tests/stack/seed-wordpress.sh` |
| `wordpress6` (6, PHP 8.4) | http://localhost:8721 | `tests/stack/seed-wordpress.sh` |
| `wordpressfloor` (6.0, PHP 7.4) | http://localhost:8722 | `tests/stack/seed-wordpress.sh` |

`tests/stack/pair-joomla.sh` and `pair-wordpress.sh` install the connector in the test sites; then `docker compose --profile tools run --rm tools composer test:integration` runs the tests against them.

`tests/stack/cron-test.sh` calls the cron address on `web-small` (http://localhost:8702, 5 s and 64 MB) until all paired sites are read.

`composer test:integration` also runs the proof of stage 1 on `web-small` if it is running, with all paired sites and Mailpit (`docker compose --profile tools up -d web-small`); that **empties the data of `web-small`**. The development instance on http://localhost:8700 keeps its data in the volume `web_data`; its setup key is `/var/threadcare/setup-key.php` in the `web` container.

The development instance and Mailpit are also behind the shared Traefik proxy of the machine, at http://threadcare.localhost and http://mail.threadcare.localhost. The stack needs the network `dev-proxy` for that, with or without a proxy: create it once with `docker network create dev-proxy`.

Mails of the stack go to Mailpit (http://localhost:8701; SMTP `mailpit:1025` without encryption), where `composer test:integration` looks for the summary.

`tests/stack/demo.sh` fills the development instance with sites in every state (the six test sites and made-up ones: up to date, incomplete, not answering, refusing, stale, never read) and sends a summary to Mailpit, to look at the web interface. It leaves the account alone; run it again to get the states back.

The administrator of every test site is `seedadmin`; the password is the default of `SITE_ADMIN_PASSWORD` in the compose file.

The images are not the newest releases, so the sites have updates pending, which is what the spikes need. Automatic updates of WordPress are switched off so that they stay pending.

The scripts run in Git Bash (Windows), Linux or macOS and can be run again at any time. To start over, `docker compose --profile joomla --profile wordpress down -v` removes the sites and their databases.

Inside the stack the sites are reached as `http://joomla6/`, `http://wordpress7/` and so on, but they were installed as `localhost:<port>`. Signed `POST` requests to the connectors work under both names; WordPress redirects a front page asked for under the other name, which the check after an update (stage 2) has to deal with.

`tests/stack/fresh-test.sh` is the proof of stage 4 (docs/PHASE4.md, section 3). It starts `fresh` (Apache, 5 s and 64 MB, `open_basedir`, an empty volume), installs a release there with the web installer, updates it, rolls a broken release back, goes back to the first one and calls the cron address in between. It needs no other service, takes under a minute and removes its container and volume.

## Updates

`tests/stack/update-test-joomla.sh`, after `pair-joomla.sh`, updates extensions and a template on the three Joomla sites under each setting of *ThreadCare may*. It makes its extensions and their update server (`tc-test/` in the site) anew on every run and leaves the sites on *Report only*.

`tests/stack/package-test-joomla.sh`, after `pair-joomla.sh`, installs a package of its own (a component and a plugin) on the three Joomla sites, looks whether the connector names the package each came with, and removes it again.

`tests/stack/update-test-joomla-core.sh [image tag]` updates Joomla itself, starting from 5.4, 6 and 5.2 on PHP 8.1. It makes a site of its own on port 8713 for each (service `joomlacore`, database `joomlacore`) and removes it again when all went well; the other sites keep their old releases, which the other tests rely on.

`tests/stack/update-test-wordpress.sh`, after `pair-wordpress.sh`, does the same as the Joomla script for a plugin, a theme and a translation on the three WordPress sites. `tests/stack/update-test-wordpress-core.sh` updates WordPress itself on a throw-away site on port 8723 (service `wordpresscore`, database `wpcore`), from 6.0 on PHP 7.4, from 6 and from 7.1. `tests/stack/presence-test-wordpress.sh`, after `pair-wordpress.sh`, proves who counts as being at work (stage 9) on the three sites; `tests/stack/presence-test-joomla.sh`, after `pair-joomla.sh`, does the same for Joomla.

`tests/stack/run-test.sh` makes whole runs with `bin/threadcare update` on the WordPress 7 and Joomla 5 sites: check, updates, a package that cannot be had, an update that takes the site down, the mail, the block and ticking it off. With `TC_RUN=1` the two core scripts update through such a run instead of calling the connector themselves.

`tests/stack/auto-test.sh` is the proof of stage 3: it sets rules on the WordPress 7 site and lets the cron address alone update it, behind a backup by ThreadSafe (needed as below). Outside the window nothing starts; inside it a patch and a minor update are installed, a major one waits, what is set to never stays, and the history says the rules did it; at the end a failing update blocks the site and sends the mail. The activity file says the rules started the run, that a backup was made and that the run is done, and has the failed run. (`pair-wordpress.sh` leaves a plugin there that offers an update without a package, like a paid plugin without a licence: the first run skips it and installs the rest.)

`tests/stack/together-test.sh` starts a run on each of two WordPress sites together, as the page of all updates does, and has the cron address alone finish them (stage 3c; needs ThreadSafe as below).

`tests/stack/joomla-superuser-test.sh` logs into the backends of the three Joomla sites as a member of the group *Administrator* and as a Super User, and checks that only the Super User sees the pairing string of the connector and changes its settings.

`tests/stack/web-run-test.sh` is the proof of stage 2 (and, at its end, of the activity of stage 6: what the run did is on *System > Activity*, narrowed to a site, with the link to the run): it walks through the web pages of a new instance inside the tools container, with a run on the WordPress 7 site behind a backup by ThreadSafe, one on Joomla 5 without, Joomla 6 on *report only*, and a failed update with its mail. It needs the ThreadSafe repository next to this one (or `THREADSAFE_DIR`), with its `vendor/` (`composer install` there); the service `threadsafe` runs it from that source, read only.

`tests/stack/slow-test.sh`, after `pair-wordpress.sh`, puts a gateway (`gateway.php`, a container of its own for the run) before the WordPress 7 site that gives up after six seconds with 504, and lets the download of an active plugin take longer (`fixtures/wordpress-slow.php`, there for the run only). The run must end as done although the site answers 503 meanwhile. Then the search for updates takes longer than the gateway waits (the same fixture, and `fixtures/joomla-slow-server.php` as the update server of a Joomla dummy): the site must know the job while it still searches. The Joomla part calls the connector itself, on Joomla 6, and needs `pair-joomla.sh`.

## Vulnerabilities

`tests/stack/security-test.sh` is the proof of stage 8: a WordPress 7 site with an empty stand-in plugin under the name and an old version of a real one, and the Joomla 6 site, are read by a new instance that fetches the vulnerabilities from the real database. They are mailed once, listed, set aside and brought back, and the site's rule for security updates is saved. It needs the internet and takes a few minutes.

## Passkeys

`tests/stack/passkeys.sh` is the browser proof of stage 5: headless Chrome or Edge with a virtual authenticator adds passkeys, logs in with one and removes it, against a new instance in a `tools` container on 127.0.0.1:8788 (`PASSKEY_PORT`). It needs Node 22 or newer and a browser on the host, no other service, and removes its container.
