# Stage 3c: all pending updates on one page

Status: **built (2026-12-15), all 4 packages.** Set aside when stage 3 was planned ("afterwards"). The overview shows how many updates each site has, and a site's updates page lets a person choose and start; with ten sites that is ten visits. This stage puts all pending updates of all sites on one page and starts the runs together.

## 1. Done when

A page *Updates* in the menu lists every site with pending updates and, under it, each pending update with a box. A person ticks updates across sites, confirms once, and one run per site starts. The page then shows each run with its progress, and the runs go on without anybody watching the page. A failing run blocks only its own site; the others finish. The site pages and the history look as if each run had been started on its own page.

## 2. What it does

### 2.1 The page

- **One block per site that has something pending,** the sites with the most pending updates first; sites without a pending update are not listed. Each pending update shows what the site's own updates page shows: name, installed and offered version, the kind (patch, minor, major) and, if the rules are on, what they will do with it.
- **What cannot be chosen is shown, with the reason, and has no box:** the site does not allow it (*report only*, a major update on a site set to small), a run is going or a failed one is not ticked off, the connector is too old to update, or no backup choice is made (with the link to the site's page to make one). The reasons are the ones the updates page gives; the checks are shared with it, not copied.
- **Quick choices without script:** *tick patches*, *tick patches and minor*, *tick none*, as buttons that reload the page with the choice made; a script may only add *all of a site*. The box of a major update is never ticked by a quick choice.
- The selection is one form for the whole page.

### 2.2 Confirming and starting

- *Review* leads to one confirmation page that lists, per site, the components, the versions and the backup before it: the same statements as the single page, repeated for each site. *Update now* starts one run per site with `Runner::create`, the same call as the single page.
- A site that cannot be started (it changed meanwhile: a run began, the backup source was removed, another version is offered than the confirmation showed) is named at the top of the following page; the other runs have started. Nothing is started for a site without a backup choice.
- No new run type: runs, steps, checks, blocks and mails are those of [PHASE2.md](PHASE2.md).

### 2.3 Going on without the page (decided)

A page that steps one run after the other would take an hour for ten sites and stop when the tab closes. So a run started here is carried on by the cron address as the runs of the rules are, without the pause meant for abandoned runs (`Run::$byRules` becomes a run that is *unattended*, with who started it kept apart: *by the rules*, *together*, a person). The page shows the runs with a refresh every few seconds and, for each, the link to its run page, where a person may still step by hand. The overview shows *Updating* as before.

The history says *started together* for such a run, as it says *by the rules* for the others.

### 2.4 What this does not do

No window and no waiting time: this is by hand, now. No selection by rule across sites ("update all minor updates of every site tonight" is what the rules do). No change to the rules page, the schedule page or ThreadSafe.

## 3. Work packages

1. **The collection (built: `src/Updating/Choice.php`, `Option`, `Hindrance`):** one place that says for every site what may be chosen and why not, shared by the updates page and the new one (`src/Web/` or `src/Updating/`; the single page uses it afterwards). Unit tests.
2. **The page with the quick choices (built: `src/Web/UpdatesPage.php`, page `pending`)** and the menu entry *Updates*; confirmation page. Unit tests, snapshot of the page.
3. **Starting the runs and carrying them on (built: `UpdatesPage::start`, `Run::together`, `tests/stack/together-test.sh`):** one run per site, failures of one start not stopping the others; `Run` gets its *started by* (rules, together, person) and the watcher advances every unattended run; the history says it. Stack test: two sites started together, finished by the cron address alone.
4. **Proof and documentation (built: `tests/stack/web-run.php`, [WEB.md](WEB.md), [INSTALL.md](../INSTALL.md)):** `tests/stack/web-run.php` with two sites (WordPress 7 behind a backup by ThreadSafe, Joomla 5 without), [WEB.md](WEB.md), [INSTALL.md](../INSTALL.md).

## 4. Risks

| Risk | What holds |
|---|---|
| Ten backups at once load the backup host | A run waits for its backup like any other. The watcher gives every open run one step after the other within its time budget and asks one that waits for its backup again only after two seconds. ThreadSafe makes one backup at a time: the others wait there for their turn, for which a run has six hours ([PHASE2.md](PHASE2.md) 3.3) |
| A selection made on an old reading | The confirmation page and the start check again; a site that changed is named and skipped |
| One failing site hides in a long page | Failed and blocked sites come first on the page and in the overview, as they do there |
| The cron address is not called | The page says so as the updates page does: runs left alone for two minutes wait for it; the run pages still step by hand |

## 5. Decided

Runs started together are carried on by the cron address, as the runs of the rules are (2.3). The page only shows them. Chosen 2026-12-15.
