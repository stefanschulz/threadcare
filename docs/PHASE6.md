# Stage 6: the activity

Status: planned (2026-12-21); all six work packages built; package 6, the owner's try on the real host with 0.1.0-rc.11, is done: an update run showed in the activity.

What ThreadCare has done, and what became of it, on one page: the updates and their results, the sites that were added or taken away, what was changed in the settings, the logins. Today there is the history of each site (`data/runs/`) and `data/auth.log`, but nothing that spans the sites and the kinds of action. ThreadSafe has this as its audit log (`src/Admin/AuditLog.php`, *System > Activity*, its docs/PHASE4.md 3.2); ThreadCare gets the same, for its own events.

## 1. Done when

- Every action in section 3.1 leaves one entry in `data/activity.log`.
- The overview shows the last five entries, with a button to the whole list.
- *System > Activity* shows the last 50 entries, newest first, and can be narrowed to one site and to one kind of event.
- An entry about a run leads to that run in the history of the site.
- No entry holds a secret, and the file does not grow without limit.
- The actions of the command line are in it too.

| In | Out |
|---|---|
| one file of events, written by the actions of ThreadCare | the history of the runs: it stays where it is and is linked to, not copied |
| the last five on the overview, the last 50 and two filters under *System > Activity* | search in the text, paging back through rotated files, export |
| a rotation at a size, as ThreadSafe has | a database, a new data format |
| a mail about events | the reading of a site by the cron address while it succeeds (see 3.1) |

## 2. What is taken from ThreadSafe

The idea and the care of its `AuditLog`: one JSON object per line, values only single and short, a key that sounds like a secret is left out whatever the caller passes, rotation at a size with two older generations, a bucket for what a visitor can cause as often as it likes (`recordLimited`). The class is small, so it is written anew for ThreadCare (`src/Activity/`) and not copied; what ThreadSafe learned about it is in its docs/PHASE4.md. ThreadSafe itself is not changed.

## 3. Design

### 3.1 What is written

One line: `time`, `event`, `user` (`admin`, `cli`, `cron`, `rules`), `address` (of the visitor, where there is one), `site` (id) and `name` (the name of the site then, so that an entry about a removed site still reads) where a site is meant, and a few more single values.

| Kind | Events |
|---|---|
| updates | `run.start` (by hand, by rules, together), `run.done`, `run.failed`, `run.refused`, `run.ticked` (a failed run ticked off); the backup before it: `backup.done`, `backup.failed`; each with the id of the run |
| reading | `read.failed` and `read.recovered`: only when a site starts or stops failing, not on every try; `read.manual` for *Read now* and *Read all* |
| sites | `site.add`, `site.rename`, `site.pair`, `site.remove`, `site.update-choice` (backup source, *report only*), `site.rules` (what was set, not the secrets) |
| system | mail settings changed, test mail, `mail.failed` (once per failure, not per try); the time zone; backup connection paired, read again or removed |
| login | `login`, `logout`, `login.failed` and `passkey.failed` (limited: the first 20 an hour, then counted), `passkey.add`, `passkey.rename`, `passkey.remove`, `password.change`, `two-factor.on`, `two-factor.off` |
| ThreadCare | `self-update.staged`, `self-update.switch`, `self-update.rollback`, `self-update.failed` |
| command line | the same events as above, with the user `cli`, for what `bin/threadcare` changes (`admin password`, `admin passkey`, `site ...`, `update`, `tick`) |

`auth.log` stays as it is: it holds the slowing down of wrong attempts and is read by the throttle. The activity says the same in a form to read.

### 3.2 The file

`data/activity.log`, mode 0600, appended with a lock. Rotated at 2 MiB; two older generations are kept (`activity.log.1`, `activity.log.2`). `recent(n, filter)` reads the newest file first and the older ones when it needs more. It is data of the installation: it is neither part of a release nor replaced by an update, and a release that does not know it ignores it, so going back a release loses nothing. The file of a failing disk or a full volume must never stop an action: a write that fails is dropped and the action goes on.

### 3.3 Where the entries are made

- The runs: `Runner` makes the entries of a run from the points where it already moves a run on (`create`, `settle`, `fail`, `close`, `tick`), so by hand, by rules and from the command line the same way.
- Reading: where the cron round and *Read now* store a reading, the change from answering to failing and back is noticed by comparing with the reading before.
- Web pages and commands: the page or command that does the change writes its entry, once the change has been made, never before.
- A site that is removed leaves its entries; they say `name` as it was.

An `Activity` object is handed to those classes as a dependency, with a null variant for tests and for the places that do not have one yet.

### 3.4 Showing it

- Overview: below the tiles *Recent activity*, five lines with time, what happened in words, the site; *See more* leads to the whole.
- *System > Activity* (a new tab, between *Security* and *Update*): 50 lines, each with the time in the time zone of the installation, the user, the sentence, the site as a link and a link to the run where there is one. The filters are links and need no script: all sites or one, and all kinds or one of *updates*, *sites*, *system*, *login*, *ThreadCare*. A line that failed is marked as such by its text, not by colour alone.
- The sentences are made from the event and its values by one function, in English, so that an entry of an older release still reads after the wording changes.

## 4. Tests

Unit: the log (a secret key left out, a long value cut, a list dropped, rotation, two generations, the limited bucket, a write that fails, a damaged line skipped), the sentences, each action that writes (a run by hand and by rules, a failing and a recovering site, an added and a removed site, a login and a refused one, a passkey, a self-update), the two filters, the link to a run, a removed site that still reads. Stack: a pass of `web-run-test.sh` and `auto-test.sh` checks that the runs they make appear in *Activity*, in the order and with the words expected.

## 5. Work packages

One commit each, `Phase 6, work package N: ...`.

**As built (package 1):** `src/Activity/`: `Activity` (the interface the actions get), `ActivityLog` (the file), `NullActivity`, `Entry` (a line, with its kind), `Sentences`. Names of values that sound like a secret are dropped, so a passkey is called `device` in an entry. `recent(count, site, kind)` reads the newest file first.

**As built (package 2):** `Runner` (a run starts, a backup is made, a run is done, failed, refused or ticked off), `Checker` (a site that starts or stops failing) and the page and command that read by hand write their entries. The classes take an `Activity` as their last, optional argument; cron, command line and web pass an `ActivityLog`, tests a `NullActivity` or their own log. A run says who started it (`admin`, `cli`, `rules`); its later entries say `-`, since the cron address carries it on. A step that backs up nothing (*no backup*) writes no `backup.done`.

**As built (package 3):** the pages write their entries where they save: a site added, renamed, paired again, removed, its choice of backup and its rules; the time zone; mail settings, the test mail and a test mail that failed; the connection to the backup source; the passkeys; the setup of the password and of the second factor; login and logout; the three steps of ThreadCare's own update, and its failures. Refused logins and passkeys go through `Throttle::failed()`, which writes at most 20 an hour and counts the rest. The command line writes what it changed (`site add`, `remove`, `set backup`, `backup add`, `backup remove`, `admin password`, `two-factor off`, `passkey remove`, `self-update` and its failure) with the user `cli`; a site added that does not answer yet is written although the command ends with an error; `site remove` keeps the name of the site. There is no cron address to renew, so no event for it. The first step of an update of ThreadCare (`self-update.staged`) does not name a version.

**As built (package 4):** `src/Web/ActivityPage.php`: the tab *System > Activity* (`?page=system&part=activity`, between *Security* and *Update*) and the block *Recent activity* below the overview. The filters are links (`kind=` one of `updates`, `sites`, `system`, `login`, `threadcare`; `site=` the id; *only this* next to a site), a site that is gone is shown with its old name and *(removed)*, a failed or refused entry is red and says so in words. The time is in the time zone of *System > Automatic*. Looked at in the browser, dark scheme.

**As built (package 5):** `tests/stack/web-run.php` ends with checks of *System > Activity* after what the run through the web pages did (runs, together, failed, ticked, sites, mail, reading by hand, the link to a run, the filter by site, the overview); `tests/stack/auto-test.sh` reads `data/activity.log` for the run by the rules, its backup and its end. On this stack the first run of that test ends *failed*: `pair-wordpress.sh` leaves a plugin whose package cannot be had, which the old checks did not notice; the test takes either end. Both ran green. WEB.md has a section *Activity* and the files, CHANGELOG.md the entry.

| N | Content |
|---|---|
| 1 | `src/Activity/`: the log, its rotation and filter, the sentences, with their unit tests |
| 2 | the runs, the backups and the reading write their entries |
| 3 | sites, settings, rules, mail, logins, passkeys, ThreadCare's own update and the command line write theirs |
| 4 | the page: the block on the overview and *System > Activity* with its filters |
| 5 | the proof in the stack; documentation (WEB.md, INSTALL.md where it helps, AGENTS.md, CHANGELOG.md) |
| 6 | the owner's try on the real host |

## 6. Decisions

Taken as proposed on 2026-12-21; to be said if one is wrong.

| # | Question | Decided |
|---|---|---|
| 1 | The reading of a site in every cron round? | No: only when a site starts or stops failing, and the manual *Read now*. Otherwise the stream would be full of nothing. |
| 2 | Copy the history of the runs into the stream? | No: an entry per run event, linking to the run. |
| 3 | Where? | The overview shows five; the whole list is a tab of *System*, as in ThreadSafe. |
| 4 | Keep how long? | By size (2 MiB, two older files), not by age. |
| 5 | Mail about events? | No. The failure mail and the summary exist; the stream is to look at. |
