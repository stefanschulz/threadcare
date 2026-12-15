# Stage 3: automatic updates by rule

Status: **built (2026-12-15), all 7 packages.** The decisions of section 6 are settled.

Stage 2 updates what a person ticks. Stage 3 lets ThreadCare tick by the rules of [CONCEPT.md](CONCEPT.md) section 6 and start the same run, inside a time window. Nothing about the run itself changes: backup, one component after the other, check after each, block and mail on a failure ([PHASE2.md](PHASE2.md) 3.4). ThreadSafe needs no change.

## 1. Done when

A test site with the rules on is updated by the cron address alone: a patch and a minor update are installed in its window, after a backup; a major update waits; a component set to "never" stays; a failing update blocks the site and sends the mail; and the history says that the rules started the run.

## 2. What it does

### 2.1 Rules

- **Switched on per site.** A site that is paired, or was there before stage 3, stays manual until a person turns the rules on.
- **Per kind:** patch and translation automatic; minor automatic, can be set to manual; major and unclassifiable always wait. The classification is the one that exists (`src/Update/Classifier.php`).
- **Per component:** "never", "by hand" or "automatic", which wins over the kind. "Automatic" is the only way a major update of one component runs by itself. "Never" hides nothing: the update stays listed.
- **The site still sets the limit.** A site in mode `small` refuses a major update whatever the rule says; the page says so instead of trying.
- **Waiting time:** a version is taken only when ThreadCare has seen it offered for that many days (3 unless a site says otherwise, 0 allowed). ThreadCare records the first sighting; release dates are not known to it.

### 2.2 When

- One default window for the installation, which a site can replace: weekdays, from and to, in a time zone set once for the installation. Times are shown in UTC today; the window needs the local one.
- A run is **started** only inside the window; one that has started is finished.
- At most one run by the rules per site in 20 hours, also after one that changed nothing.
- The cron address must be called often enough. The System page says when the calls are too far apart for a window to be met.

### 2.3 What holds it back

No automatic run when: the site is blocked or a run is going; the last reading is old or failed; no backup source is set. The explicit "without backup" choice of a site holds for updates by hand only.

A version whose package could not be downloaded is not taken again by the rules until another one is offered. What the connector refuses changes nothing on the site and may pass (another job, little memory); it is tried again in the next window.

### 2.4 What a person sees

- The *Updates* tile of a site: the rules, the window and the waiting time, each with its pencil. The exceptions per component are on the update page.
- The update page: for each pending update what the rules will do with it and when ("tonight", "waits until the 18th", "by hand: major").
- The history: "by the rules" or the user.
- The summary mail: what was installed since the last one, by hand or by the rules, and a run that failed. A failure mails at once, as now.

## 3. Order within a run

Plugins, themes and extensions, then the core, then translations, which other updates may bring or change. A failure then stops the run before the largest step. This holds for runs by hand too.

## 4. Work packages

1. **Rules:** stored per site and component, a `Planner` that says for a reading what is taken, what waits and why. Unit tests only.
2. **First sightings and refused versions:** recorded at each reading; used by the Planner.
3. **Window and time zone.**
4. **The round starts runs** (a run is told the offered version too: WordPress can offer a patch and a major update of its core at once, and only one of them may be taken) and moves them without the pause meant for abandoned runs; order of section 3; history says who started. Stack test.
5. **Web:** settings (the time zone among them), exceptions, what the rules will do, and the hint about cron calls that are too far apart.
6. **Mails:** updates done in the summary (built: `Notifier` reads the finished runs after the previous summary; the first one looks back one period).
7. **Proof (built: `tests/stack/auto-test.sh`, WEB.md, INSTALL.md)** of section 1 against the stack, and [WEB.md](WEB.md) and [INSTALL.md](../INSTALL.md), including: switch off the automatic updates of WordPress, EasyUpdates or HTProtect on a site before turning the rules on.

## 5. Risks

| Risk | What holds |
|---|---|
| A patch breaks a site at night | Backup, check after each update, block and mail |
| Two programs update one site | Said when the rules are turned on; the connector refuses while another job of its own runs, not one of a foreign updater |
| A cron that stops | The summary mail stops; the System page shows the last call |
| The check misses a broken form | Known limit (CONCEPT 7); waiting time and "by hand" per component |

## 6. Decisions

Settled 2026-12-14:

1. **Waiting time:** 3 days by default, changeable per site, 0 allowed.
2. **Window:** one default for the installation, daily 02:00 to 05:00, changeable per site.
3. **Sites without a backup source:** never updated automatically, also when "without backup" is allowed by hand.
4. **All pending updates of all sites on one page:** not part of stage 3; an own small step afterwards.
