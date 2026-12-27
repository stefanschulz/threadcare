# Phase 2 - Update by hand, with a backup before it (stage 2)

Status: **built (2026-12-14), all 9 packages.** Proven on the Docker test sites; on 2026-12-14 a first update with a backup ran on a real site, with nothing unusual; ThreadSafe's API (its phase 19, `docs/API.md` there) is released with ThreadSafe 1.5.0. The decisions of section 8 are settled.

## 1. Goal

A person chooses pending updates of a site in ThreadCare and starts them. ThreadCare asks for a backup, updates one component after the other, checks the site after each, and writes down what happened. Nothing is updated by itself: that is stage 3.

**Done when:** on the test sites, an update started in the web interface leads to a backup by ThreadSafe, the update, the check and an entry in the history; an update that fails holds the backup, stops the site and sends a mail; a site set to *report only* refuses; and a site without a backup source is updated only if that was chosen for it.

## 2. What the spikes settled

From [PHASE0.md](PHASE0.md); the plan rests on these.

| Finding | Consequence |
|---|---|
| Both systems update through their own updaters in web requests (spikes 2, 3) | The connector calls them; ThreadCare never sends a package or an address |
| A Joomla core update takes several requests and about 100 MB of memory | An update is a job with steps; memory is checked before it starts |
| A WordPress core update is one request and cannot be resumed | Time and memory are checked before; no second try |
| `Plugin_Upgrader::upgrade()` leaves an active plugin switched off | `bulk_upgrade()` with one plugin, and the state is checked after |
| A dead update is not recognisable by the version (spike 5) | ThreadCare keeps the job; an update that did not report its end is failed |
| Download keys on the site are used (spike 4) | ThreadCare needs no keys; a refused download is reported as such |
| WordPress fixes the key into the offer at the search, and some updaters exist only in the backend | See 3.2 |

## 3. Design

### 3.1 The connector

Protocol 1 gets two calls and two fields. An older connector answers an unknown call with "not found" and sends no `allows`: ThreadCare shows such a site as "connector too old to update". No older side misreads anything, so the number stays.

| Addition | Content |
|---|---|
| `inventory`: `allows` | `report`, `small` or `everything`, as set on the site |
| `inventory`: `automatic` | whether the system still updates by itself |
| `update` | job id, kind and id of one component, installed and expected version. Starts the job or, for a known job id, only answers its state |
| `status` | job id. Runs the next step where the job has one, and answers its state |

- **The site sets the limit.** *Report only* is the default, also after updating the connector. With *small updates* the connector classifies the update itself and refuses a major or unknown one; the classification moves to `satellites/shared/` (PHP 7.4) and ThreadCare uses the same code.
- **Refuses** when the installed or offered version differs from the expected one, when another job runs on the site, or when memory or time do not suffice.
- **The job lies on the site:** started, step, finished, outcome, the messages of the updater, and the versions read again afterwards. A job id is run once. A request that breaks off can be asked about.
- **What can be updated:** Joomla core, extensions (a package counts as one) and templates; WordPress core, plugins, themes and translations. After each component the list is read again; translations come last.

**Joomla core** follows spike 2: `prepareAutoUpdate`, then `extract.php` with its one-time password, then `finaliseUpgrade()` in a new request. ThreadCare calls `extract.php` itself (section 8).

### 3.2 WordPress: searching for updates

Two findings pull against each other: a search has to be made anew before an update, because a changed download key is only taken up then; and a search made from the front of the site drops the offers of updaters that load only in the backend (which stage 1 already misses today).

**The way out (built, package 1):** the connector also answers through `wp-admin/admin-ajax.php?action=threadcare`, where `is_admin()` is true from the first line and `admin_init` runs. There it searches as the backend does: a search for plugins and themes that it did not make itself there, or that is older than an hour, is made anew. Declaring `WP_ADMIN` inside the plugin would have been too late for plugins loaded before it.

The paired address stays. The inventory names the path only (`backend`), which ThreadCare puts on the scheme, host and port it is paired with: a site cannot send it elsewhere, and a site installed under another name still works. Where the backend does not answer, the paired address is used and the inventory says what may be missing. Proof: a test plugin whose updater is there only in the backend (`tests/stack/fixtures/`), on WordPress 6.0, 6 and 7.

For `update` (package 5): make the search anew before it, as a changed download key is only taken up then.

Limit that remains: an updater that asks for a logged-in user stays invisible.

### 3.3 Backup sources

The interface of CONCEPT 8: `start`, `status`, `describe`, `hold`, `release`. Two sources in this phase:

| Source | Set per site |
|---|---|
| **ThreadSafe** | pairing string of a client (PHASE19 3.1) and the profile |
| **none** | a box to tick, with a warning; never chosen by itself |

A site with no choice cannot be updated. ThreadCare asks with a `maxAge` of one hour (section 8), so that several updates in a row use one backup. It says "written and complete", not "restorable" (PHASE19 3.5). No backup, or one too slow: no update.

ThreadSafe's `docs/API.md` is the reference for the calls (`profiles`, `request`, `status`, `hold`, `release`), the signature and the refusals. Phase 19 closed the gap this plan had found: a client may also hold a backup that `maxAge` answered with (at most 3 held backups per profile, all clients together). ThreadCare has not called the API yet.

**For package 8**, found by comparing `docs/API.md` with `BackupSource` and `Runner`:

- `request` takes a `requestId` chosen by the client; sending the same one again answers the same job. It has to be saved with the run **before** the call, so that a call without an answer can be repeated. `start` gets only the site today.
- A new job is usually `queued` and has no `backup` yet, but `Runner::backUp` calls `describe` right after `start`, and calls `start` again while `$run->backup` is empty. A second request with another `requestId` is refused (`open-request`).
- `hold` and `release` take the profile and the **backup name**, not the job id. An ended job is forgotten after 30 days, and `hold` needs the job: hold within that time, and keep the name, or a backup ticked off late cannot be released.
- `queued` and `running` both mean *not done yet* for ThreadCare; they differ in how long they may take (below). Refusals carry `error`, `message` and sometimes `retryAfter` (`too-soon`: one backup an hour on request; `open-request`; `hold-limit`): a person has to see why nothing was updated.
- Where the host of ThreadSafe cannot start a worker, each `status` call does one step of the backup: keep asking, and allow such a call much longer than an ordinary one.
- `done` covers the statuses `ok`, `ok-with-warnings` and `unverified`. A request that has not started after a day, or that nobody asked about for a day, is dropped.
- The clocks of the two hosts may differ by 120 seconds at most.

**As built (package 8):** `src/Updating/ThreadSafe/`. Three things differ from the table above:

- A pairing is made once, on *System > Backup* (or `threadcare backup add`), not per site: one client of ThreadSafe covers all its profiles, and the pairing string is shown only once there. Several ThreadSafes can be paired. A site's setting names a connection and a profile.
- `BackupSource` is `start(site, requestId, reason)`, `status(site, job)`, `hold(site, name)`, `release(site, name)`; `describe` is part of what `start` and `status` answer. The request id comes from the run, so a call without an answer is repeated safely.
- The profiles are read when pairing and on *Read profiles again*, not on every page. A remote profile whose address has another host than the site is warned about; a local profile names a path, which cannot be compared.

A refusal that waiting can cure (`open-request`, `too-soon`) and silence are retried, the latter until there were three calls without an answer over at least ten minutes, all within an hour of the request; then nothing is updated and a mail goes out. A backup that ThreadSafe has accepted may wait for its turn (`queued`) six hours from the request; once it is being made (`running`) it has an hour. The run notes both times (`backupAsked`, `backupBegan`), so they count from there and not from the start of the run, which may be long ago for a site behind others. A backup that cannot be held or released is said in the run and does not change its outcome.

### 3.4 A job in ThreadCare

One job per site and time: the chosen components, the backup, and the result of each. Steps:

1. Check the site. Already failing: stop, nothing is changed.
2. Read the inventory anew; drop what is no longer offered or not allowed.
3. Ask for the backup and follow it.
4. Per component: `update`, then `status` until it ends, then check the site.
5. Read the inventory, close the job, write the history.

**Who drives it.** The job page: with script it asks for the next step by itself, without script a *Continue* button does. The cron call takes up jobs that nobody is watching. A lock per job keeps the two apart.

**A site that gives no usable answer** while an update runs is asked again: a request can be cut off by the server while the update goes on, and a WordPress in maintenance mode answers 503 to everything, its connector too. It counts as *no longer answering* once it has been silent for ten minutes and at least three times, at the latest an hour after the update began. After such an answer the next question waits a few seconds (the command line and the run page five, the cron address goes on to the next run). Before the run fails ThreadCare reads the site once and says in the failure if the new version is installed.

**A job the site does not know** is asked about for five minutes: a connector may still be searching for updates before it notes the job ([CONNECTOR.md](CONNECTOR.md) 3a). Then ThreadCare checks the site and reads it: where the new version is installed and the site passes, the component is done; where the old one still is, it was left out; anything else fails the run.

**The check** (CONCEPT 7), done by ThreadCare from outside: front page and login page answer with the status they had before and show no PHP error; the front page also contains the text set for the site. Redirects are followed on the same host only.

**Failure.** An updater that reports an error, a check that fails, a connector that no longer answers, or a job without an end: all updates of the site stop, the backup is held, a mail goes out (site, component, old and new version, what was seen, the backup with its link, the steps to restore), and the site stays blocked until a person ticks it off. A refused download is the exception: nothing changed, so it is reported and the next component follows. It is told apart by the installed version being the old one and by what the updater said ("download failed" and the like, in English): anything else that goes wrong stops the run.

**As built (package 6):** `src/Updating/`; the runs of a site lie in `data/runs/<id>/`. Until the web interface can start one, the command line does: `threadcare site set <id> backup none`, `threadcare update <id> <kind> <component> ...`, `threadcare runs <id>`, `threadcare tick <id> <run>`. The cron address takes up a run nobody has moved for two minutes and sends a mail that is still due.

### 3.5 Web interface

- On the site page: a box per pending update, *Update selected*, and why one cannot be chosen (not allowed, connector too old, no backup chosen, blocked).
- A confirmation that names components, versions and the backup, or says that there is none. It binds the versions: the form carries each component with the version shown, and where that is not offered any more no run is started.
- The job page, the history of the site, and on the overview a mark for *running* and *needs you*.
- Settings per site: backup source, check text.

### 3.6 What stays out

Rules, windows and waiting times (stage 3), updating several sites with one click, restoring, major upgrades of Joomla (offered as before, done in Joomla itself: not tried), multisite, other backup sources.

## 4. Work packages

| # | Content | Proof |
|---|---|---|
| 1 | WordPress: search in the backend context (3.2) | the admin-only test plugin appears in the inventory |
| 2 | Protocol: `update`, `status`, `allows`, `automatic`, shared classification, job record (`docs/CONNECTOR.md`) | unit tests with fixed vectors |
| 3 | Joomla connector: site setting, extensions and templates | the three Joomla test sites |
| 4 | Joomla connector: core | 5.4 and 6 |
| 5 | WordPress connector: site setting, plugins, themes, translations, core | the three WordPress test sites |
| 6 | ThreadCare: jobs, check, history, failure mail, source *none* | unit tests; stack test with a forced failure |
| 7 | Web interface (3.5) | stack test; checked in the browser |
| 8 | Backup source ThreadSafe (**needs phase 19**) | stack test with a ThreadSafe instance |
| 9 | Stack proof from an empty data directory, `INSTALL.md`, `docs/WEB.md` | the "done when" of section 1 |

The order is the order of work. Packages 1 to 7 do not wait for ThreadSafe; until package 8 the only source is *none*, so they are tried on test sites only.

**Package 9, as built:** `tests/stack/web-run-test.sh` is the proof of section 1, since package 8 with the backup: from an empty data directory through the web pages, a WordPress site behind a ThreadSafe (files and database), Joomla with the source *none*, a site on *report only*, and a failed update with held backup, mail, block and tick. The ThreadSafe is the repository next door, run from its source.

## 5. Tests

Unit tests for the protocol, what a site allows, the steps of a job and every way it can fail. Stack tests per connector; the dummy extensions and the update server of spike 4 give updates that can be made to fail. Integration tests seed the sites anew, since updates change them.

## 6. Security

The code that changes a site exists from this phase on. It is off until the administrator of the site allows it, takes no package, address or code from outside, and runs one named component per signed request. A leaked connector secret can then trigger what the site allows, from the sources the site already trusts (CONCEPT 9). The one-time password of Joomla's extractor and the secret of a ThreadSafe client are secrets like the connector's: in `data/`, never in logs.

## 7. Risks

| Risk | Answer |
|---|---|
| An update breaks a real site | Backup first; the block; test sites before real ones |
| A slow shared host ends the request | Jobs and `status`; limits checked before; not tested on a real host |
| `admin-ajax.php` is closed by a security plugin | Shown as refused; the front address stays for reading |
| Paid updaters behave unlike the standard ways | Reported as a failed or refused update; spike 4 covers the standard ways only |
| The check misses a broken form | Said in the documentation; it finds a dead site |
| ThreadSafe is older than its API | A real instance needs ThreadSafe 1.5.0 or newer; a stack test runs it from its source |

## 8. Decisions

### 8.1 Settled

- By hand only; no rules act in this phase (CONCEPT 10).
- Only the updater of the system; the site sets the limit; no backup, no update (CONCEPT 3).
- No automatic second try after a failed update.
- ThreadCare calls Joomla's `extract.php`, as Joomla's automated update does it from outside; the site does not request itself (2026-12-13).
- The setting of the site holds for updates by hand too: a major update needs *everything* (2026-12-13).
- A backup may be one hour old, not configurable (2026-12-13).
- No real site before package 8; a staging copy with a backup of its own at most (2026-12-13).
- No second factor again before an update: the session had it, and the confirmation names what happens (2026-12-13).

### 8.2 Open

Nothing. The gap in phase 19 about holding a backup is closed (3.3).
