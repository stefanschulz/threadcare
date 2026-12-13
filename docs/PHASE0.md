# Phase 0 - Spikes before stage 1

Status: **done** (spike 4 on 2026-12-13, with extensions of its own in place of a paid one).

| # | Question | State |
|---|---|---|
| 1 | Does somebody continue Panopticon (AGPL) as a community project? If so, compare before building. | **done: no** (2026-12-12) |
| 2 | Joomla 5 and 6: read the inventory and update an extension and the core from a plugin of one's own, within the limits of a web request. | **done: yes**, with limits (2026-12-12) |
| 3 | WordPress: the same for core, plugins, themes and translations. | **done: yes**, with limits (2026-12-12) |
| 4 | Paid extensions with download keys: does the system's updater work with the keys stored on the site? | **done: yes** for the standard ways, with two catches on WordPress (2026-12-13) |
| 5 | An update that dies halfway (time limit, memory): what state is left, and how is it recognised? | **done** (2026-12-12) |

The Docker sites for spikes 2 to 5 are described in [tests/stack/README.md](../tests/stack/README.md). Throw-away code of the spikes goes to `tools/spikes/`.

## Spike 1: a continuation of Panopticon

### Result

**Nobody continues it, as far as could be seen on 2026-12-12.** There is nothing to compare with, so ThreadCare goes ahead as its own project. The news is four days old: look again before stage 1 starts.

### What was announced (2026-12-08)

- Akeeba Ltd declared Panopticon end of life, effective immediately, together with three other products ([announcement](https://www.akeeba.com/news/1792-software-discontinuation-notices-december-2026.html)). The reason given: the time it takes to handle issues found with AI is not justified for software with few users.
- The [repository](https://github.com/getpanopticon/panopticon) is archived and read-only since that day. Its README calls 2.6.0 the final release and rules out a paid version, citing the EU Cyber Resilience Act.
- The [organisation](https://github.com/getpanopticon) has four repositories, all archived: the application, the Joomla connector, the connector for Joomla 3, and the WordPress connector. All under the AGPL.

### What was looked for

- **Forks:** the forks made from 2026-12-08 on that were checked are bare copies, with the same last push as the original. None of the forks that were read states that it takes over.
- **Takeover:** no announcement by Akeeba or anybody else was found.

### Limits of this check

- The GitHub discussions did not render, so a thread about a fork could have been missed. Only two pinned titles were readable.
- The list of forks (30) was read in part.
- Not examined: how long the container images and update servers stay reachable.

### What it means for ThreadCare

- The connectors of Panopticon are a **reference** for spikes 2 and 3: they show how inventory and updates are done in Joomla and WordPress. They are not a base: nobody will follow new versions of the systems with them.
- They are AGPL. GPL-3.0 code and AGPL-3.0 code may be combined, but the AGPL parts stay AGPL, with its duty to offer the source to users over a network. So **read, do not copy**, unless the owner decides otherwise otherwise ([CONCEPT.md](CONCEPT.md) 12).

## Spike 2: Joomla 5 and 6 from a plugin

### Result

**It works through web requests, with Joomla's own updater.** A throw-away system plugin (`tools/spikes/joomla/`) read the inventory, updated an extension and updated the core on 5.4.10 to 5.4.12 (PHP 8.3) and 6.2.0 to 6.2.2 (PHP 8.4), under `max_execution_time=30` and `memory_limit=128M`. Afterwards the front page and the administrator login answered with 200.

| Step | 5.4 | 6.2 | Peak memory |
|---|---|---|---|
| Inventory with a fresh search for updates | 1.3 s | 1.3 s | 4 to 8 MB |
| Extension update (tiny dummy plugin) | under 0.1 s | under 0.1 s | 4 MB |
| Core: download, checksum, `update.php` (32 MB package) | 3.8 s | 3.2 s | **97 to 99 MB** |
| Core: extraction (13,000 files) | 1.4 s | 1.4 s | not measured |
| Core: database and finishing | 0.6 s | 0.6 s | 6 to 8 MB |

### How

- **Inventory:** `#__extensions` (the version is in `manifest_cache`; all 250 entries had one) and `#__updates` after `com_installer`'s `findUpdates()`; the core from `com_joomlaupdate`'s `refreshUpdates()` and `getUpdateInformation()`.
- **Extension:** `com_installer`'s `UpdateModel::update([update_id])`.
- **Core**, the way of Joomla's automated update: `prepareAutoUpdate($version)` (refuses another version than asked for), then `administrator/components/com_joomlaupdate/extract.php` (`startExtract`, `stepExtract`, `finalizeUpdate`) with the one-time password it returned, then, in a new request that runs the new code, `finaliseUpgrade()` and `cleanUp()`.

### What it means for the connector

- A core update is **several requests**, not one `update` call. `update` and `status` (CONCEPT 4.2) must carry it as a job with steps. Who calls `extract.php` is still to be designed: ThreadCare (it then gets the one-time password) or the connector itself.
- **Memory is the tight limit:** the download step needs about 100 MB, so it is not expected to work with 64 MB. The connector should check before it starts.
- **Compare versions, do not trust the list:** after the core update `#__updates` still listed the version that had just been installed.
- Joomla 5.4 and later have automated core updates of their own. A site under ThreadCare has to switch them off, as with other updaters.

### Not tested

- A major upgrade (5 to 6), and database changes of any size.
- Extraction over several requests: it finished in one.
- A large extension, a package or one with an install script; the dummy had no checksum (Joomla warned and went on).
- A slow host: the download was fast, and `max_execution_time` on Linux does not count waiting.
- A real shared host (`open_basedir`, file permissions, FTP-owned files, a web application firewall).

## Spike 3: WordPress from a plugin

### Result

**It works through web requests, with WordPress's own upgraders.** A throw-away plugin (`tools/spikes/wordpress/`) read the inventory and updated a plugin, a theme, translations and the core (7.1.4 to 7.1.5, 6.9.4 to 7.2) under `max_execution_time=30` and `memory_limit=128M`. Afterwards front page and login page of both sites answered with 200. The site could write its files directly (`get_filesystem_method()` = `direct`).

| Step | Duration | Peak memory |
|---|---|---|
| Inventory with a fresh search for updates | 0.9 s | 8 to 10 MB |
| Plugin (Akismet) | 5.5 to 6.1 s | 6 MB |
| Theme | 3.6 s | 4 MB |
| Translations (4 packs) | 2.5 s | 6 MB |
| Core, minor (partial package) | 3.7 s | 12 MB |
| Core, major | 8.5 to 12 s | 20 to 24 MB |

### How

- **Inventory:** `wp_version_check()`, `wp_update_plugins()`, `wp_update_themes()`, then the `update_*` transients and `wp_get_translation_updates()`.
- **Updates:** `Plugin_Upgrader`, `Theme_Upgrader`, `Language_Pack_Upgrader`, `Core_Upgrader` with `Automatic_Upgrader_Skin`, after including `wp-admin/includes/admin.php`, `upgrade.php` and `class-wp-upgrader.php`.

### What it means for the connector

- **`Plugin_Upgrader::upgrade()` leaves an active plugin deactivated.** `bulk_upgrade()` with one plugin kept it active. The connector uses `bulk_upgrade()` or reactivates, and checks the state afterwards.
- **Core minor updates are hidden from `get_core_updates()`**: they are only in the `update_core` transient, as `autoupdate` offers. The inventory must read that.
- **One step is one request and cannot be resumed.** Unlike Joomla's extractor, the core update runs in one go; 12 s here leaves little room on a slow host with a limit of 30 s (spike 5).
- A plugin or theme update already updates translations on the way, and more translations can appear afterwards: translations come last in a run, and the list is read again.
- A major core update can add bundled themes.
- Automatic updates of WordPress must be off on a site under ThreadCare (as `AUTOMATIC_UPDATER_DISABLED` is on the test sites).

### Not tested

- A database upgrade by the connector itself: after the core update `db_version` was already current before `wp_upgrade()` was called, and what had upgraded it was not established. The connector should call it in a new request anyway and compare `db_version`.
- Sites that need FTP credentials to write files.
- A multisite, a localized core package, large or paid plugins (spike 4).
- A slow or real shared host.

## Spike 5: an update that dies halfway

### Result

**A dead update can be recognised, but not by the version number, and a WordPress site may be left in a state that nothing running inside it can repair.** The PHP processes of a test site were killed during updates (`tools/spikes/interrupt/`), at chosen delays after the first changed file. This stands for a host that ends a process; each case was run once.

**WordPress**, core 6.9.4 to 7.2:

| Killed after | Site | Left behind | Run again through the site |
|---|---|---|---|
| 0.1 s | works, files partly changed | `core_updater.lock`, `wp-content/upgrade/` | refused ("Another update is currently in progress"); works once the lock is deleted |
| 1 s | **503** (maintenance); **500** once `.maintenance` is deleted | the same and `.maintenance`; 336 checksum warnings | **not possible** |
| 2.5 s | works, update complete | nothing | "latest version" |

**WordPress**, Akismet, killed at the first change: **503**, `.maintenance`, the plugin's directory gone (the old one lies in `wp-content/upgrade-temp-backup/`).

**Joomla**, core 6.2.0 to 6.2.2:

| Killed | Site | Left behind | Run again |
|---|---|---|---|
| in the extraction, 159 of 4540 files | front page and administrator 200 | `update.php`, the package in `tmp/`; version still 6.2.0 | succeeds |
| in the extraction, 3491 of 4540 files | 200 | the same | succeeds |
| extraction complete, not finalised | 200 | the same; **the version already says 6.2.2** | succeeds |
| 64 MB memory limit | 200 | nothing: the download fails with a 500 before anything changes | - |

### How to recognise it

- **ThreadCare keeps the job.** An update that was started and did not report its end is failed or unknown, whatever the site says now.
- **WordPress:** `.maintenance`, the `core_updater.lock` option, entries in `wp-content/upgrade/` and `upgrade-temp-backup/`; for the core, `get_core_checksums()` against the files. The clean test image already has one warning (`wp-config-docker.php`).
- **Joomla:** `update.php` in `com_joomlaupdate`, the package in `tmp/`. The version alone misleads in both directions.
- **From outside:** the check of CONCEPT 7 sees the 500 and the 503.

### What it means for ThreadCare

- **The backup before an update is what saves a site**, and restoring is a person's task, as the concept says. No automatic second try after a dead core update.
- The connector cannot be relied on to answer after a failure: when WordPress is broken, the plugin does not run. A silent connector is a failure, not a reason to wait.
- WordPress core updates carry the higher risk (one request, not resumable). Consider making major core updates manual only (already the default) and checking the free memory and time limit before any core update.
- A repair script that runs without the CMS is conceivable; it is not part of the concept.

### Not tested

- A full disk, a lost database connection, a death during database changes (the finishing step of Joomla, `wp_upgrade()`).
- A Joomla major upgrade, where a half-copied tree is more likely to break the site; a dead Joomla extension update.
- Whether WordPress recovers by itself after `.maintenance` expires (10 minutes) or puts the plugin back from `upgrade-temp-backup/`.

## Spike 4: paid extensions with download keys

### Result

**Yes: an update started by a plugin of one's own uses the key stored on the site.** Run with extensions of our own and a small update server that announces freely and hands out the package only for the right key (`tools/spikes/keys/`: `joomla.sh <service> <port>`, `wordpress.sh <6|7>`), on the three Joomla and on the WordPress 6 and 7 test sites. The only paid licence at hand (AcyMailing, bound to one website at a time) was not used.

**Joomla** (5.2 on PHP 8.1, 5.4, 6; all alike):

| Case | Outcome |
|---|---|
| Download key of Joomla (`<dlid>`): none, or a wrong one | offered, not installed: "Error connecting to the server: 403" and `COM_INSTALLER_PACKAGE_DOWNLOAD_FAILED` |
| The right key | installed |
| The right key entered after the search for updates | installed, without searching again |
| Key added by an installer plugin of the vendor (`onInstallerBeforePackageDownload`) | installed |

**WordPress** (6 and 7, an updater of the plugin's own on `pre_set_site_transient_update_plugins`):

| Case | Outcome |
|---|---|
| No key, or a wrong one | offered, not installed: "Download failed. Forbidden" |
| The right key, entered after the last search | **not installed**: the address of the package, with the old key in it, was fixed at the search |
| The right key, after a new search | installed |
| Updater loaded only in the backend (`is_admin()`), search by a front request | **not offered**: the connector does not see the update |
| The same after a search in the backend | offered, and a front request can install it; the next search from the front drops it again |

What it means for stage 2:

- A failed download is reported clearly on both systems. ThreadCare should show it as "check the download key on the site"; it never needs the key itself.
- WordPress: search anew before an update, as a key may have changed. That collides with updaters loaded only in the backend, whose offer a search from a front request removes. The stage 2 plan has to decide how the connector searches; declaring the backend (`WP_ADMIN`) for its own requests is an option that was not tried.
- Stage 1 already: on WordPress, updates of plugins whose updater runs only in the backend can be missing from ThreadCare.

The server has to name the file (`Content-Disposition`): Joomla otherwise takes the name from the address and cannot unpack it. That concerns vendors, not ThreadCare.

### Not tested

- A real vendor: licences bound to a domain or a number of sites, keys that expire, updaters that work in other ways (another filter, their own download, a check of the address of the caller).
- Themes, translations and packages with keys; checksums.
