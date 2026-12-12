# ThreadCare

Update management for remote websites (Joomla and WordPress): one overview over all sites, and updates by rule with a backup before them. The update companion of ThreadSafe. Written in plain PHP 8.4.

> **Not usable yet.** The project is in its first phase (spikes). See [docs/CONCEPT.md](docs/CONCEPT.md) for what it is meant to be.

## Documentation

- [AGENTS.md](AGENTS.md): rules, how to run the checks, where the project stands
- [docs/CONCEPT.md](docs/CONCEPT.md): what it is for and why it is built this way
- [docs/PHASE0.md](docs/PHASE0.md): the spikes before stage 1
- [tests/stack/README.md](tests/stack/README.md): the Docker test stack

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

Not decided yet (recommended: GPL-3.0-or-later, see [docs/CONCEPT.md](docs/CONCEPT.md) section 12). Until then no license is granted.
