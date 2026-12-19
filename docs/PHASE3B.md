# Stage 3b: the schedule of all sites

Status: **built (2026-12-15).** A small step after [PHASE3.md](PHASE3.md), asked for once the rules ran on more than one site: the windows and rules are set on the page of each site, and nobody sees them side by side.

## 1. Done when

One page, *Schedule* in the menu, shows every site with: whether the rules are on and what they take, its window (its own or the default of the installation), when the rules will start a run next, how many updates are pending and how many of them the rules will take, and the last run the rules started. The rules and the window of several sites are set at once. A site that nothing is started for says why.

## 2. What it does

- **A table, one row per site,** sortable by name, next start and rules. Sites that start nothing come last when sorting by next start. Times are in the time zone of *System > Automatic*, as that page says.
- **Next start** is the one the page of the site's updates gives for the first pending update the rules take: the next opening of the window, but not before the day after the last run by the rules, and not before a waiting time is over. When the rules are off, the site is held (blocked, old reading, no backup source, the site allows nothing) or nothing is to be taken, that is written there instead.
- **The switch** in the second column turns the rules of one site on or off (the power symbol is filled while they are on); what they take and the waiting time stand under the next start.
- **One site:** its name leads to its page; the pen in the window cell opens an overlay for its own window, or back to the default.
- **Setting several at once:** tick sites, then *Automatic on*, *Automatic off*, *Use the default window*, or *Set one window* (an overlay). Waiting time, minor updates and the exceptions of a site stay as they are. Turning the rules on says how many of the sites have no backup source and so update nothing yet.
- **The hint about cron calls too far apart** shows on top, as on *System > Automatic*.
- Nothing new is stored: the page reads and writes the rules the site pages use (`SiteStore::rules`).

## 3. Work packages

1. **The page and the setting of several sites** (`src/Web/SchedulePage.php`, menu entry, `tests/Unit/Web/SchedulePageTest.php`).
2. **Proof in the web test** (`tests/stack/web-run.php`) and [WEB.md](WEB.md).
