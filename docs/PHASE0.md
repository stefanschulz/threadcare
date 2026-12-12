# Phase 0 - Spikes before stage 1

Status: **in progress.** Spikes 1 and 2 are done, spikes 3 to 5 are open.

| # | Question | State |
|---|---|---|
| 1 | Does somebody continue Panopticon (AGPL) as a community project? If so, compare before building. | **done: no** (2026-12-12) |
| 2 | Joomla 5 and 6: read the inventory and update an extension and the core from a plugin of one's own, within the limits of a web request. | **done: yes**, with limits (2026-12-12) |
| 3 | WordPress: the same for core, plugins, themes and translations. | open |
| 4 | Paid extensions with download keys: does the system's updater work with the keys stored on the site? | open |
| 5 | An update that dies halfway (time limit, memory): what state is left, and how is it recognised? | open |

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
- They are AGPL. GPL-3.0 code and AGPL-3.0 code may be combined, but the AGPL parts stay AGPL, with its duty to offer the source to users over a network. So **read, do not copy**, unless the owner decides otherwise together with the license ([CONCEPT.md](CONCEPT.md) 12.2).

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
