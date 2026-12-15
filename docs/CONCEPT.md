# ThreadCare - concept

Status: **concept, 2026-12-12. No feature is built yet.** Where the work stands: [AGENTS.md](../AGENTS.md).

ThreadCare is a PHP web application for the update management of remote websites (Joomla and WordPress): the update companion of ThreadSafe.

## 1. Why

Akeeba Panopticon was discontinued (announced 2026-12-08, and nobody continues it, see [PHASE0.md](PHASE0.md) spike 1). Today HTProtect reports updates of Joomla sites by e-mail, and EasyUpdates installs small updates on WordPress sites. What is missing:

1. **One overview** of all sites, whatever their system.
2. **Updates by rule, with a backup before them.**

A button to update by hand comes along, but it is not the point.

## 2. What it is not

- Not a backup program: it asks one for a backup.
- Not a restore tool: after a failed update a person restores.
- Not an uptime monitor: it looks at a site when it works on it.
- Not part of ThreadSafe: it may change code on a site, and ThreadSafe must not.

## 3. Principles

- **Same kind of host as ThreadSafe:** plain PHP on shared hosting, one cron address, all work in small resumable steps, no need for `exec`.
- **The site sets the limit.** What may be done is configured on the site. ThreadCare can ask for less, never for more.
- **Only the updater of the system.** ThreadCare says "update X". It never sends a package or a download address.
- **No backup, no update.** Updating without one is an explicit choice per site, never a fallback.
- **When in doubt, a person.** What cannot be classified waits.

## 4. Parts

```
                 asks for versions, asks for updates
  ThreadCare  ------------------------------------------>  update connector on each site
      |
      |          request a backup, follow it, hold it
      +------------------------------------------------>  backup source (first: ThreadSafe)
```

### 4.1 The web application

- Web interface with a login and a second factor.
- The list of sites, their inventory, rules, runs and history.
- A scheduler with its own maintenance windows.
- E-mail.

### 4.2 The update connector

A small Joomla extension and a small WordPress plugin, **separate from the backup connector** of ThreadSafe, with their own secret. Paired with a string, signed requests, like ThreadSafe's connectors. They live in [satellites/](../satellites/README.md).

| Call | Does |
|---|---|
| `inventory` | CMS, extensions, themes and PHP with installed and offered versions; what the site allows |
| `update` (one component, expected target version) | runs the updater of the system; refuses if the offered version differs or the site forbids it |
| `status` | the result of an update that takes more than one request |

On the site: *report only* (the default after installing), *small updates*, or *everything*.

## 5. The overview

One table over all sites: system and version, PHP, number of open updates, which of them are small, major or unknown, last contact, last run, and whether something waits for a person. Per site: the components, the rules and the history. A site that does not answer is shown as such, not as "up to date".

A daily or weekly summary by e-mail, plus a mail at once when something failed.

## 6. Rules

| Kind of update | Default |
|---|---|
| Patch (x.y.**z**) | automatic |
| Minor (x.**y**) | automatic, can be set to manual |
| Major (**x**) | manual |
| Version that cannot be classified | manual |

- The core of WordPress counts differently: a new x.y (6.8 to 6.9) is a major update. A renewed translation counts as a patch.
- A rule per site, with exceptions per component (never, manual, automatic).
- A maintenance window per site.
- Optional waiting time: only versions that are some days old.

Version numbers promise nothing. A "patch" can break a site, and some extensions do not use such numbers. WordPress core counts the second number as a major release (6.8 to 6.9), so the classification is per system.

## 7. A run

1. Read the inventory of the site.
2. Pick what the rules allow. Nothing: done.
3. Ask the backup source for a backup and follow it. Failed or too slow: **no update**, send a mail.
4. Update **one component after the other**. After each, check the site.
5. On a failure: stop all updates of this site, hold the backup, send a mail, wait until a person ticks it off.
6. Write what was done into the history.

**The check after an update:** the front page and the login page answer with the expected status, contain a text that can be set per site, and show no PHP error. It finds a dead site, not a broken form.

**The failure mail** names the site, the component with old and new version, what the check saw, the backup with its name and link, and the steps to restore. Often it is enough to switch off one plugin. If the update changed the database, only the whole backup helps.

## 8. Backup sources

ThreadCare knows backups only through a small interface, so that ThreadSafe is one source among possible others.

| Question | Meaning |
|---|---|
| start | make a backup of this site |
| status | running, done or failed |
| describe | name, time, where to find it, how far it was checked |
| hold / release | keep it until the case is closed (not every source can) |

| Source | State |
|---|---|
| **ThreadSafe** | first and only source to be built; uses the interface of ThreadSafe's phase 19 (`docs/API.md` there) |
| Akeeba Backup on the site | later, if a site needs it. It has a remote interface; version 2 of it was announced as deprecated in 2026. Not examined |
| UpdraftPlus on the site | later, if a site needs it. Not examined |
| none | explicit choice per site |

A local source is started through the update connector. Its backup often lies on the same server, ThreadCare cannot check it, and "successful" means something else for each program. In return such programs can usually restore over the existing site.

For ThreadSafe `done` means *written and complete*, not *proven restorable* (PHASE19.md 3.5). ThreadCare says it that way.

## 9. Security

| Risk | Answer |
|---|---|
| ThreadCare is taken over | The attacker can only trigger updates that the site allows, from the sources the site already trusts |
| A connector secret leaks | It works for one site; signed requests with time and nonce; pairing can be renewed on the site |
| The connector is a door into production | Off until paired, no file access, no code from outside, answers a plain "not found" to strangers |
| The key for ThreadSafe leaks | It can request and hold backups, not read them |
| ThreadCare stops working unnoticed | The summary mail is sent even when there is nothing to report |

## 10. Stages

Each stage is useful by itself. The web interface may use small scripts of its own (the rule is in [PHASE1B.md](PHASE1B.md), section 2). Before stage 2 comes a small phase for the frame of the web interface ([PHASE1B.md](PHASE1B.md)). Installing and updating ThreadCare itself is stage 4 ([PHASE4.md](PHASE4.md)); further backup sources come later, if a site needs one.

| Stage | Content | Needs ThreadSafe work |
|---|---|---|
| 0 | Spikes ([PHASE0.md](PHASE0.md)) | no |
| 1 | **Overview and mails, read only:** web application, both connectors with `inventory` | no |
| 2 | Update by hand from ThreadCare, with a backup before it ([PHASE2.md](PHASE2.md)) | yes (Phase 19) |
| 3 | **Automatic updates by rule** | no more |
| 4 | Installing and updating ThreadCare itself ([PHASE4.md](PHASE4.md)) | no |
| later | Further backup sources (Akeeba, UpdraftPlus), if a site needs one | no |

HTProtect and EasyUpdates keep running until stage 3 takes over on a site. Two programs must not update the same site, so then their automatic updates are switched off there.

## 11. Cost

The web application is the smaller part. Lasting work are the connectors: new versions of Joomla and WordPress, and extensions with their own ways to update.

## 12. Decisions

### 12.1 Settled

- The name is **ThreadCare** (2026-12-12). A trademark and domain check is still to be done before anything is published.
- Its own repository (this one).
- Project and documentation language is English (2026-12-12).
- The layout of the repository follows ThreadSafe (2026-12-12).
- License: GPL-3.0-or-later (2026-12-12).
- Storage: files, as ThreadSafe; reconsider if the history needs queries (2026-12-12).
- PHP of the connectors: Joomla 5 and 6 on PHP 8.1, WordPress 6.0 on PHP 7.4 (2026-12-12).
- Mail: SMTP, with the mail function of PHP as the simple choice (2026-12-12).

### 12.2 Open, with a recommendation

| # | Question | Recommendation |
|---|---|---|
| 1 | Reuse of code (signature, pairing, scheduler, login) | Copy at the start, make a library when both have settled |
| 2 | PHP of the web application | 8.4, as ThreadSafe |
| 3 | Sites on the same server as ThreadCare | Treated like any other, through the connector |
