# The web interface

Installation: [INSTALL.md](../INSTALL.md). Code: `public/index.php`, `src/Web/`, `src/Auth/`.

## Pages

Addresses are relative (`?page=...`), so no rewriting and no fixed directory is needed. No page needs a script except to add or use a passkey; the only one, `app.js`, adds the *Copy* buttons, switches the colour scheme and folds the menu without loading the page again, and shows on the reading buttons that they are at work. The content security policy allows scripts from files of ThreadCare alone, never inline. A menu stands on the left (on a narrow screen on top).

| Page | Content |
|---|---|
| overview | figures, a filter and one tile for each site, see below |
| `?page=readall` | *Read all* beside the title of the overview: reads every site, one after the other, for as long as a request may take (at most 50 s); what is left is read on pressing it again (a site read in the last minute is skipped). Sends no mail. |
| `?page=site&id=…` | the tile of the site, how it is reached, its server, everything installed with the newer versions, *Read now*; change the name or pair again (the id and what was read stay); remove, which forgets the site with its history of updates (the activity keeps what was done), and which waits while an update of the site runs |
| `?page=pending` | *Updates*: every pending update of all sites (see *All pending updates*) |
| `?page=schedule` | *Schedule*: rules, window and next start of every site |
| `?page=presence` | *Presence*: who is at work on the sites (see *Somebody at work*) |
| `?page=vulnerabilities` | *Vulnerabilities*: the known vulnerabilities of what is installed |
| `?page=add` | name and pairing string; reached by *Add a site* beside the title of the overview, and by a tile there while there is no site |
| `?page=system` (`&part=mail`) | mail settings, test mail, the error of the last attempt to send |
| `?page=system&part=cron` | when it was last called; the cron address, a crontab line for it and the command, each with a *Copy* button |
| `?page=system&part=security` | *Sign-in*: the passkeys, to add, rename and remove (see *Passkeys*) |
| `?page=system&part=backup` | the connections to ThreadSafe |
| `?page=system&part=automatic` | the time zone and the window of the sites without their own |
| `?page=system&part=vulnerabilities` | where known vulnerabilities are read from |
| `?page=system&part=update` | a new version of ThreadCare (see *System > Update*) |
| `?page=system&part=activity` | what ThreadCare did (see *Activity*) |

## The overview

The figures count sites (need attention: not fresh, or the update check incomplete) and pending updates. The filter is a group of radio buttons that `app.css` reads; it needs no script and is not remembered. A new filter needs its rule there.

A tile shows the website with its version, PHP and the number of active extensions (all but the core; on Joomla, of the lines of *Installed*). Newer versions stand beside the website and PHP, extension updates below, each with *patch*, *minor*, *major* or *unknown*. Below that stand errors, problems of the update check and, for a site that is not fresh, the time of the last successful read. Sites with problems come first, then those with the most updates. For a site whose automatic updates are on and that has updates pending, a row *Automatic* of the tile says when they run by themselves (in the time zone of *System > Automatic*, with the number of updates if the rules do not take all), or why none is coming.

*Installed*, on the site's page, lists a Joomla package, or a component with its modules and plugins, as one line; the parts are behind *+ n parts*, which needs no script. A part with an update is always shown. The line is named after the component where the package has exactly one, else after the package. Parts belong by the package the connector names (from 0.6.0), and without one by a shared name: the element, or for a plugin its folder, is that of a component or a package. Two of one name and version are one line in any case. Only the list is folded; updates, rules and vulnerabilities know every extension. WordPress has no such groups.

The hint beside PHP comes from php.net's list of supported releases, which the cron address fetches once a day (`data/php-releases.json`). Nothing about the sites is sent. *old* means that the branch of the site is no longer supported. ThreadCare cannot update PHP, and these hints are not counted as updates. Without the list there is no hint.

Colours: red is a site that does not answer or refuses, ochre a list that is stale or incomplete, blue pending updates, green up to date; every state also has its word. The badge of a step differs in weight, not in colour alone: *patch* outlined, *minor* tinted, *major* and *old* filled, *unknown* dashed. Text keeps a contrast of at least 4.5:1 in both schemes.

The fonts (IBM Plex, `public/fonts/OFL.txt`) and most colours are those of ThreadSafe (blue is added, the ochre of warnings is moved away from red); light or dark follows the system, or is chosen with *Auto / Light / Dark* in the menu. The choice is kept per browser in the cookie `tc_theme` (one year), which holds no secret and is therefore not `HttpOnly`; the login pages obey it too. *Fold the menu* narrows it to its icons, kept the same way in the cookie `tc_nav`; on a narrow screen there is nothing to fold.

An update whose package cannot be had (mostly a missing licence or download key) is counted apart, as *without package*, on the tile, on *Updates*, in the summary mail and on the command line, and the component says *no package*.

## What the states mean

| State | Meaning |
|---|---|
| fresh | read within the last 36 hours; only such a site can be "up to date" |
| stale | the last reading is older |
| unreachable | no answer, or a server error |
| refused | the site answered something else: not paired, connector off, clocks more than 120 s apart |
| never read | added, not read yet |

The command line writes "(old)" after the pending updates of a list that is not current, and "(update check incomplete)" if the site could not ask all its update sources.

## Access

- One administrator, `admin`. The password is stored as a hash (Argon2id, else bcrypt).
- The second factor (TOTP, ten recovery codes) is mandatory: with the password alone, nothing else is open. A passkey counts as both factors by itself.
- A session ends after 2 hours without a request, after 12 hours in any case. One that was ended by logging out, or by a change of the password or the second factor, stays ended, also where a request of it was still running. Its cookie is `HttpOnly`, `SameSite=Strict`, and `Secure` over HTTPS.
- Every change is a POST that needs the token of the session and must come from a page of ThreadCare.
- Wrong setup keys, passwords and codes are slowed down (up to 5 minutes between attempts) and noted in `data/auth.log`. The limit is per installation, not per address: somebody who keeps guessing also delays you.
- Behind a proxy that ends HTTPS, PHP does not see HTTPS: the cookie is then not marked `Secure`, and the pages warn.

## Passkeys

A passkey is a second way in beside the password and the code, not a replacement: the setup stays password and code, and both keep working. *Log in with a passkey* on the login page asks the device for one confirmation (PIN, finger or face) and logs in.

- **Adding:** *System > Sign-in*, *Add a passkey*, with a name and the password. Up to 10. The page shows when each was added and last used, and whether the device syncs it.
- **Removing** asks for the password too. Adding and removing end all other sessions.
- **Where they work:** over HTTPS (or on `localhost`), under a host name, never under an IP address. A passkey belongs to the address it was added at: after a move to another one it is of no use, and the password with the code is the way in. Behind a proxy that ends HTTPS, where the pages warn that the connection is not encrypted, passkeys do not work.
- **The server** needs `ext-openssl` or `ext-sodium`.
- **What they do not help against:** someone who holds the unlocked device or a session cookie. A synced passkey is as safe as the account that syncs it.
- **Without the web interface:** `php bin/threadcare admin passkey` lists them, `remove <name>` and `remove-all` remove them and end all sessions. `admin password` and `admin two-factor off` leave them in place.

## Activity

What ThreadCare has done and what became of it, in one list: *System > Activity* shows the last 50 entries, the newest first, and the overview the last five under its tiles (*See more* leads to the tab). Each entry has the time (in the time zone of *System > Automatic*), who did it (*you*, `cli`, `rules`, or a dash where ThreadCare carried on by itself), what, and the site. The links *All*, *Updates*, *Sites*, *System*, *Login* and *ThreadCare* narrow the list to one kind, *only this* beside a site to one site. An entry about a run has *Details* that lead to the run in the history of the site; a site that is gone is shown with the name it had, and *(removed)*. A failure is red and says so in words.

What is written (`data/activity.log`, one JSON line each, never a secret or a password):

- **updates:** a run started (by hand, by the rules, together with other sites, from the command line), its backup, its end (done, failed with the reason, refused), a failed run ticked off;
- **sites:** added, renamed, paired again, removed, the choice of backup and the rules; *Read now* and *Read all*; a site that starts to fail and one that answers again. The readings of the cron address are not listed while they work;
- **system:** the time zone, the mail settings, the test mail and a mail that could not be sent, the connection to the backup source;
- **login:** logins and logouts, refused logins and passkeys (the first 20 an hour, then they are only counted), passkeys added, renamed and removed, the password and the second factor set up or changed;
- **ThreadCare:** the update of ThreadCare itself: unpacked, switched, gone back, failed;
- what the command line changes, with the user `cli`.

`auth.log` stays as it is: it holds the slowing down of wrong attempts. The activity file is rotated at 2 MiB, two older ones are kept (`activity.log.1`, `.2`); a write that fails never stops the action. It is data of the installation, not part of a release.

## Files in `data/`

| Path | Content |
|---|---|
| `account.json`, `two-factor.json` | the login |
| `passkeys.json` | the passkeys (public keys only) and the address they were added at |
| `activity.log`, `activity.log.1`, `.2`, `activity-limits.json` | what ThreadCare did; how many refused logins were written this hour |
| `passkey-key.php`, `passkey-spent.json` | signs the challenge of a passkey login; challenges already used |
| `sessions/` | logins |
| `sites/`, `readings/` | the sites with their connector secrets, and what was read |
| `cron-secret.php`, `cron.lock` | the cron address |
| `php-releases.json` | the supported PHP releases |
| `mail.json`, `mail-state.json` | mail settings (with the SMTP password), what was mailed |
| `setup-key.php` | only until the password is set |
| `attempts-*`, `auth.log` | the slowing down of wrong attempts |

## Updates by hand

- **Before the first one** a site needs a backup choice (on its page, in the box *Updates*; the pencil beside it): a profile of a paired ThreadSafe, or to update without a backup. The same box holds the check: front page and login page must answer as before, and a text of your choice may be required on the front page. The name of a site and a new pairing are changed by the pencils beside them.
- **ThreadSafe** is paired once, on *System > Backup*: make a client there (*System > API* in ThreadSafe) with the profiles of your sites and add the connection with its pairing string. A profile added later: *Change profiles* beside the client in ThreadSafe (1.7.0 or newer), then *Read profiles again* on the tile. Each connection is a tile; a tile takes a row, and its table of profiles says which site uses which (folded away when there are several connections). Before an update ThreadSafe backs up the profile; a backup younger than an hour serves. A backup may wait six hours for its turn in ThreadSafe and has one hour once it is being made; a ThreadSafe that does not answer is given up after ten minutes of silence. Without a backup nothing is updated. The backup of a failed update is held until the run is ticked off. It is *written and complete*, not proven restorable, and a restore goes into an empty directory and database.
- **The updates of a site** have a page of their own, with the history: *Update* on its tile in the overview and on the site’s page. The history keeps the newest 100 runs of a site; beyond them stay those still going, those that failed and were not ticked off, and those whose mail has not gone. There every pending update has a box; what the site does not allow cannot be chosen. An update without a package can be chosen, with a warning, since a key may have been entered after the last reading; it will probably fail. *Update selected* leads to a confirmation that names components, versions and the backup. Only those versions are installed: where the site offers another by the time of *Update now*, nothing is started, and the page says which component changed, from which version to which.
- **The run page** shows each component with its outcome and what the updater said. While the run is going, the page takes the next step by itself (without script: *Continue*). Left alone for two minutes, the cron address goes on with it.
- **Stopping:** *Stop* on the page of a running run, *Stop all waiting updates* on *Updates*. What is being updated is finished and checked; nothing further is started. A run stopped before the site was touched ends as not started. Stopping does not switch the rules off.
- **A failed run** blocks the site until it is ticked off on its page. The overview shows *Updating* or *Needs you*.

## Automatic updates

On a site's page, the tile *Updates* has *Automatic updates* (called the rules in the documentation and the code: off until turned on, minor updates or patches only, the days a version waits) and *Window*. Its update page says for each pending update what the rules will do and when, and takes an exception per component: by its kind, automatic, by hand, never. *System > Automatic* holds the time zone and the window of the sites without their own. When the cron address is called further apart than a window lasts, that page and *System > Cron* say so.

- **The schedule of all sites** is the page *Schedule* in the menu: rules, window and next start of every site in one table, and the rules or the window set for several sites at once.
- **What the rules do:** the cron address starts a run for a site with the rules on, inside its window, after a backup, and at most one in 20 hours. Patches and translations by themselves; minor updates unless the site is set to patches only; a major or unclassifiable update waits for a person unless its component is set to *automatic*. A version is taken only after it has been offered for the waiting time. A component set to *never* stays, and stays listed. No rule takes an update without a package, whatever its setting; a run that finds this only at its fresh reading skips it and says so.
- **What holds them back:** a blocked site, a run going, a reading that is old or failed, no backup source (*Update without a backup* holds for updates by hand only), and the limit the connector sets on the site (*report only* or *small updates*).
- **A failing update** blocks the site like any other run and mails at once. The history says *automatically* for runs they started. The summary mail lists what was installed since the previous one, by hand or automatically.
- **Set the time zone first** (*System > Automatic*; it is UTC until you do): the window is read in it.

## All pending updates

The menu entry *Updates* lists every site with a pending update, held-up sites first, then those with most. A site that cannot be updated says why (a run is going or failed, the connector is too old, no backup choice); the others have a box for every update the site allows. *patches*, *patches and minor* and *none* tick by kind; a major update is never ticked for you. The core of a Joomla site paired over `http` cannot be chosen, nor do the rules take it (docs/CONNECTOR.md). *Review the selection* shows the components and the backup of each site before anything starts.

*Update now* on the page of confirmation starts one run for each site with something chosen and leads back to *Updates*, which follows the runs (it renews itself every few seconds while one goes). A site that changed meanwhile is named and skipped; that includes a site that offers another version of a chosen component than the confirmation showed. The runs are carried on by the cron address, as the runs of the rules are: closing the tab does not stop them, and a cron address that is not called does. The history says *started together*.

In the box *Backup before an update* the profiles of ThreadSafe stand by name: first the one that looks like the site (its domain in the address or path of the profile, or the same name), which is preselected when there is just one and taken only by *Save*; profiles another site has stand last. What the chosen one backs up is shown below.

**A step of a run** may take minutes. The run page asks for it in the background and renews itself; under PHP-FPM and LiteSpeed the answer is sent before the step is worked on. `public/.htaccess` tells LiteSpeed not to stop PHP for that. A host that kills PHP itself after a fixed time still cuts a step off; the next call goes on where it was noted.

## System > Update

Replaces ThreadCare by another release, in an installation from a release (a clone is updated with `git pull`). The page says when a newer release exists (asked from GitHub once a day, by the cron calls, or at once with *Check for a newer version*) and then offers *Get X.Y.Z*: the package and its signature are downloaded and used only if the signature fits ([PHASE4.md](PHASE4.md) 2.9). Or the person uploads `threadcare-X.Y.Z.zip` and its `.zip.sig`, or puts both into `<home>/updates/`. A build without a public key (`src/Release/release-key.pem`) asks for the SHA-256 instead and offers no button. Beginning asks for the password and a code of the second factor again. The package is verified and unpacked, and only *Switch to X.Y.Z* replaces the running version; if the new one does not answer, the old one and the data are put back. The previous release stays on the host, and the same page goes back to it.

## Vulnerabilities

The page lists the known vulnerabilities of what is installed on the sites, the worst first: severity, product and affected versions, the record with its source, and each site with the installed version and whether the offered update fixes it, no update is offered, or nothing fixes it yet. *Does not apply* sets a finding aside for a site, *Does apply* brings it back. A finding that is gone stays listed for 30 days. Where a Joomla product has a component or package, its version alone says whether the modules and plugins of the same name are concerned: their own numbers often say nothing about the product. A vulnerability of WordPress itself is one finding with the smallest update that ends it, although the connector offers two (the one within the installed branch and the newest release). The newest ones stand below the tiles, and a tile says how many it has. The records are fetched by the cron address and kept in `data/vulnerabilities/`; nothing about the sites is sent. *System > Vulnerabilities* chooses where from: the European Vulnerability Database (the choice until it is changed), the National Vulnerability Database of NIST, or both. With neither, nothing is looked up and what is known stays as it was: it still counts on the tiles and in the summary, which say on what day the sources were last read. The page says for each source when it was last read, or how far a running full read is; *System > Activity* notes a source read through and one that has not answered for a day. Nothing found does not mean safe: matching goes by names, and not every vulnerability has a record.

Where mail is set up, one goes out at once for what concerns a site for the first time, and again when an update that ends it is offered; the first one waits until the sources have been read through. On the page of a site, *Updates that end a known vulnerability do not wait* drops the waiting days for such an update.

## Somebody at work

*Presence* asks, when *Check now* is pressed, the sites that are ticked, or all that the filter (*All*, *Joomla*, *WordPress*) shows when none is,  how many editors and administrators were seen in the last 15 minutes, and says above the list whether all sites are free. *Who is there?* on a site's page asks that one. The confirmation before an update by hand says it too; it is a warning, the update can be started anyway.

A site that does not answer, whose connector is too old to say, or that was not asked because the request ran out of time is *unknown*, never free. Nothing of the answers is kept. Each site has 10 seconds; those that could not be read last time are asked last.

**The rules wait** while somebody is at work: a site is asked just before a run would start, and no run starts while somebody is there. The next call of the cron address asks again, within the window; an update that ends a known vulnerability waits too. A site that cannot say does not wait. The activity notes it once per window, and when a site was held back in three windows in a row, one mail says so. Runs already going are not stopped, and there is no switch for it.
