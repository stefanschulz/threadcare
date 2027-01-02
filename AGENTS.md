# Working on ThreadCare

For anyone - person or coding agent - who continues work on this project without having followed its history. Read this first, then [docs/CONCEPT.md](docs/CONCEPT.md) (what and why) and the plan of the current phase ([docs/PHASE1.md](docs/PHASE1.md)).

## What this is

A PHP web application for the update management of remote Joomla and WordPress sites: one overview, and updates by rule with a backup before them. The update companion of ThreadSafe (a separate repository, usually next to this one as `../threadsafe`). PHP 8.4+.

## Where the project stands

| Phase | Content | State |
|---|---|---|
| 0 | Spikes ([docs/PHASE0.md](docs/PHASE0.md)) | all five done |
| stage 1 | read only: overview and mails ([docs/PHASE1.md](docs/PHASE1.md)) | built (all 8 work packages); in use with a real site |
| 1b | frame of the web interface: System page, light and dark, logo ([docs/PHASE1B.md](docs/PHASE1B.md)) | built (all 4 packages) |
| stage 2 | update by hand, with a backup before it ([docs/PHASE2.md](docs/PHASE2.md)) | built (all 9 packages); a first update with a backup ran on a real site |
| stage 3 | automatic updates by rule ([docs/PHASE3.md](docs/PHASE3.md)) | built (all 7 packages) |
| stage 3b | the schedule of all sites ([docs/PHASE3B.md](docs/PHASE3B.md)) | built |
| stage 3c | all pending updates on one page ([docs/PHASE3C.md](docs/PHASE3C.md)) | built (all 4 packages) |
| stage 3d | stopping update runs ([docs/PHASE3D.md](docs/PHASE3D.md)) | built (both packages); not yet tried on a real host |
| stage 4 | installing and updating ThreadCare itself ([docs/PHASE4.md](docs/PHASE4.md)) | built (all 10 packages); installed and updated on a real host |
| stage 5 | login with a passkey ([docs/PHASE5.md](docs/PHASE5.md)) | built (all 7 packages); installed on a real host, login with the computer's own passkey tried there |
| stage 6 | the activity: what was done and what became of it ([docs/PHASE6.md](docs/PHASE6.md)) | built (all 6 packages); tried on a real host, an update run shows in the activity |
| stage 7 | updates whose package cannot be had ([docs/PHASE7.md](docs/PHASE7.md)) | built (all 5 packages); not yet tried on a real site |
| stage 8 | security updates ([docs/PHASE8.md](docs/PHASE8.md)) | built (all 6 packages); in use, first findings on a real site |
| stage 9 | is somebody working on a site? ([docs/PHASE9.md](docs/PHASE9.md)) | built (packages 0 to 6); in use on real sites |
| stage 10 | a product of several extensions as one ([docs/PHASE10.md](docs/PHASE10.md)) | built (packages 0 to 3); not yet tried on a real site |

Stage 2 uses ThreadSafe's phase 19 (`../threadsafe/docs/API.md`), released with ThreadSafe 1.5.0; the stack runs ThreadSafe from its source.

## Rules

- **Language:** everything in the repository - documentation, comments, identifiers, CLI output, commit messages - is English.
- **No real data in the repository.** Site addresses, inventories and backups of real sites never enter the repository, logs or documentation. `data/`, `*.zip` and `*.sql` (except `tests/fixtures`) are ignored; keep it that way.
- **Secrets:** passwords are never command line options, never in logs or reports.
- **Commit only when asked, never push.** The owner pushes. Commit messages: `Phase N, work package M: <what>`, a body that says why, the tests that prove it.
- **Do not widen scope.** The plan's work packages are the unit of work. When the plan turns out wrong, fix the plan text in the same commit as the code.
- **Documentation is part of the work.**
- **The passkey code exists twice.** It was copied from ThreadSafe (`src/Auth/`, `PasskeyHost`, `LoginChallenge`, the script): a security fix in one project must be looked at in the other ([docs/PHASE5.md](docs/PHASE5.md), section 2).
- **ThreadSafe stays as it is.** Changes there belong to its own repository and its own plan.

## Running the checks

The host PHP is not the reference. Use the `tools` container:

```bash
cd .docker
docker compose --profile tools run --rm tools composer install     # once
docker compose --profile tools run --rm tools composer check        # lint + PHPStan level 8 + unit tests
```

The test sites (Joomla, WordPress) are described in [tests/stack/README.md](tests/stack/README.md).

## Map of the code

| Path | Content |
|---|---|
| `public/` | the only directory that is served; `index.php` is the front controller |
| `src/` | the application, PSR-4 `ThreadCare\` |
| `src/Activity/` | the log of what ThreadCare did, `data/activity.log` (stage 6) |
| `src/Auth/`, `src/Web/` | password, second factor, passkeys and sessions; the web pages |
| `src/Security/` | known vulnerabilities: the sources and what is kept of them, `data/vulnerabilities/` (stage 8) |
| `src/Rules/` | rules of automatic updates and what they take (stage 3) |
| `src/Updating/` | update runs: steps, check of the site, history, failure mail, backup sources |
| `satellites/` | what is installed on a managed site: the update connectors |
| `bin/threadcare` | command line (`src/Cli/`) |
| `tests/Unit`, `tests/Integration` | PHPUnit; integration tests need the stack |
| `tests/stack/` | scripts that set up the Docker test sites |
| `src/Release/` | the release package and the layout of a home: ZIP writer and reader, manifest, builder, pointer, data format, preflight, web installer (stage 4) |
| `stub/` | the stub of the document root and the launcher of a home (stage 4) |
| `tools/spikes/` | throw-away code of the spikes |
| `.docker/` | the development stack |
| `data/` | working data of a running instance (ignored) |

## Next steps

Stage 10, a product of several extensions as one line ([docs/PHASE10.md](docs/PHASE10.md)), is built; it needs a try on real sites, with the Joomla connector 0.6.0.

Stage 9, whether somebody is at work on a site ([docs/PHASE9.md](docs/PHASE9.md)), is built and proved on the test sites; it needs both connectors anew (WordPress 0.7.0, Joomla 0.5.0) and a try on real sites. Stage 1 as planned in [docs/PHASE1.md](docs/PHASE1.md), work packages 1 (protocol) and 2 (Joomla connector, [docs/CONNECTOR.md](docs/CONNECTOR.md)) are built; package 3 (WordPress connector) is built too; package 4 (site store, client, classification, `bin/threadcare`) too; package 5 (cron address, `src/Schedule/`, stack test `tests/stack/cron-test.sh`) as well; package 6 (web interface, `src/Web/` and `src/Auth/`, copied in part from ThreadSafe) too; package 7 (mail, `src/Mail/`) and package 8 (the proof in `tests/Integration/WebTest.php`, [INSTALL.md](INSTALL.md), [docs/WEB.md](docs/WEB.md)) complete stage 1. Stage 2 is planned in [docs/PHASE2.md](docs/PHASE2.md); it is built and tried on a real site; stage 3 (automatic updates by rule, [docs/PHASE3.md](docs/PHASE3.md)) is built; stage 4, installing and updating ThreadCare itself ([docs/PHASE4.md](docs/PHASE4.md)), is built and tried on a real host. Stage 5, login with a passkey ([docs/PHASE5.md](docs/PHASE5.md)), is built and tried on a real host (0.1.0-rc.10). Stage 6, the activity ([docs/PHASE6.md](docs/PHASE6.md)), is built and tried on a real host (0.1.0-rc.11). Stage 7, updates whose package cannot be had ([docs/PHASE7.md](docs/PHASE7.md)), is built and tried on the test sites, not yet on a real one. Integration tests: `tests/stack/seed-joomla.sh`, `pair-joomla.sh` (the same for `wordpress`), then `composer test:integration` in the tools container. Spike 4 (download keys, [docs/PHASE0.md](docs/PHASE0.md)) left a decision on WordPress for the stage 2 plan.
