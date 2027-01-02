# ThreadCare

Update management for remote websites (Joomla and WordPress): one overview over all sites, and updates by rule with a backup before them. The update companion of ThreadSafe. Written in plain PHP 8.4.

> **Version 1.10.1.** It shows the pending updates and known vulnerabilities of your sites, updates them by hand or by rule behind a backup of ThreadSafe, installs from one file and updates itself. It also says whether somebody is at work on a site, and waits with automatic updates while so. See [docs/CONCEPT.md](docs/CONCEPT.md) for what it is meant to be.

## Documentation

- [INSTALL.md](INSTALL.md): installing from a release, setting up the sites, updating and going back
- [docs/WEB.md](docs/WEB.md): the web interface, its states and its protection
- [AGENTS.md](AGENTS.md): rules, how to run the checks, where the project stands
- [docs/CONCEPT.md](docs/CONCEPT.md): what it is for and why it is built this way
- [docs/PHASE0.md](docs/PHASE0.md): the spikes before stage 1
- [docs/PHASE1.md](docs/PHASE1.md): the plan of stage 1
- [docs/CONNECTOR.md](docs/CONNECTOR.md): the protocol and the two connectors
- [tests/stack/README.md](tests/stack/README.md): the Docker test stack

## Command line

Install a connector on the site, switch pairing on there, then:

```bash
php bin/threadcare site add "My site" --pairing-file=pairing.txt   # or paste the pairing string when it waits
php bin/threadcare site list
php bin/threadcare site show my-site
php bin/threadcare check                                            # read all sites now
php bin/threadcare presence                                         # is somebody at work on a site? (stage 9)
```

Sites and what was read from them lie in `data/` (or the directory named by `THREADCARE_DATA`). The files under `data/sites/` hold the connector secrets: keep them private, and delete the pairing file after use.

## Web interface

Point the document root of the web server at `public/` (PHP 8.4 with `openssl`), and use HTTPS. The first visit asks for the key in `data/setup-key.php`, which proves that the installation is yours, and for a password of at least 10 characters. After the first login a second factor is set up with an authenticator app; keep the recovery codes. A passkey can then be added under *System > Sign-in* as a second way to log in.

Without the phone and the codes: `php bin/threadcare admin two-factor off`. A forgotten password: `php bin/threadcare admin password`.

## Mail

The page *System*, part *Mail*, sets up where mails go, with `mail()` of the host or SMTP, and sends a test mail. ThreadCare sends a summary daily or weekly, also when there is nothing to report, and a mail of its own when a site stops answering (two failed attempts in a row), an update fails or a known vulnerability concerns a site. Both leave with a call of the cron address: without it, nothing is mailed. `php bin/threadcare mail summary` sends the summary at once.

## Regular reading

The overview shows the address. It does the work: `https://<your installation>/cron/<secret>` (or `index.php?cron=<secret>` where addresses are not rewritten). `php bin/threadcare cron` shows the path and when it was last called. Let a cron job or a cron service call it every few minutes; each call reads the sites that are due, as far as its time reaches.

The web server and the command line share `data/`, whose files only their owner can read: run `bin/threadcare` as the same user as the web server.

## Development

PHP tooling runs in a container:

```bash
cd .docker
docker compose --profile tools run --rm tools composer install
docker compose --profile tools run --rm tools composer check   # lint, PHPStan (level 8), unit tests
docker compose up -d --build                                   # the web interface on http://localhost:8700
```

All code, comments and documentation are written in English.

## License

GPL-3.0-or-later, see [LICENSE](LICENSE).
