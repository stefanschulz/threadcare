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

`tests/stack/pair-joomla.sh` installs the connector in the Joomla sites; then `docker compose --profile tools run --rm tools composer test:integration` runs the tests against them.

The administrator of every test site is `seedadmin`; the password is the default of `SITE_ADMIN_PASSWORD` in the compose file.

The images are not the newest releases, so the sites have updates pending, which is what the spikes need. Automatic updates of WordPress are switched off so that they stay pending.

The scripts run in Git Bash (Windows), Linux or macOS and can be run again at any time. To start over, `docker compose --profile joomla --profile wordpress down -v` removes the sites and their databases.

Open point: inside the stack the sites are reached as `http://joomla6/`, `http://wordpress7/` and so on, but they were installed as `localhost:<port>`, and WordPress redirects a front page asked for under another name. The first piece of ThreadCare that asks a site over HTTP has to settle this.
