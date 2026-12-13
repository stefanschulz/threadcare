# Phase 1b: the frame of the web interface

Status: **in progress (2026-12-13). All four packages are built.** It comes before stage 2, which adds pages and controls of its own and should find the menu and the look settled.

## 1. Work packages

Each is useful by itself and is committed by itself.

| # | Package | Content |
|---|---|---|
| 1 | **System** | One page *System* with the parts *Mail* and *Cron* (tabs, `?page=system&part=…`, no script). The menu entries *Mail* and *Cron* go; the menu is then *Sites*, *Add a site*, *System*. The hint in the overview, `INSTALL.md` and `docs/WEB.md` follow. |
| 2 | **Light and dark** | A switch *Auto / Light / Dark* in the menu: a form that sets a cookie (with script, the page changes at once), from which the server writes `data-theme` on the page. *Auto* follows the system, as today. The login pages obey the cookie too. |
| 3 | **Logo** | A logo of its own in place of the placeholder, of the same family as ThreadSafe's (graphite tile, brass thread): drafts first, the owner chooses. Then the mark in the menu, the favicon, and the files in `.design/`. |
| 4 | **Menu** | An icon before every menu entry, and *Fold the menu* as in ThreadSafe: folded, the menu shows the icons only (the names stay for screen readers and as tooltips); on a narrow screen there is nothing to fold. The choice is kept per browser like the colour scheme: with script at once, without it a form. |

**Done when:** mail and cron are set up from *System* alone, the chosen scheme holds across pages and logins, the menu and the browser tab show the logo, and the menu folds to its icons. The unit tests and the stack proof (`tests/Integration/WebTest.php`) pass.

## 2. Decisions

- **Small scripts of ThreadCare's own are allowed** (changed 2026-12-13, when the owner asked for a *Copy* button; before, they were to wait for stage 2): only files of ThreadCare (`script-src 'self'`), never inline, and every page keeps working without them. The pages show names and messages that come from other sites, so nothing inline ever runs.
- The light and dark switch switches at once with the script; without it, it is a form and the page is loaded again.
- The scheme is kept per browser (cookie), not per installation.
- `.design/` becomes part of the repository with the logo, as in ThreadSafe; the drafts of the overview do not.

## 3. Later, not part of this phase

- **Updating ThreadCare itself**, as a further part of *System*. It needs releases to update from and a plan of its own; until then a new version is installed as `INSTALL.md` says.
- A button *New secret* for the cron address (*System > Cron*), for when the address has become known. Until then: delete `data/cron-secret.php`; the next visit of the page makes a new one.
- The interface in another language: not wanted for now.
