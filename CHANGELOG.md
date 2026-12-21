# Changelog

## Unreleased

## [0.1.0-rc.11]

- *Activity*: what ThreadCare did and what became of it, in one list under *System > Activity*, and the last five entries on the overview: updates and their backups, sites added or changed, settings, logins and passkeys, the update of ThreadCare itself, and what the command line changes. Refused logins are listed up to 20 an hour.

## [0.1.0-rc.10]

- Log in with a passkey: added under the new *System > Security*, it logs in with one confirmation on the device. Password and code work as before. If someone else may have been in, also run `bin/threadcare admin passkey remove-all`.
- *Updates*: *Tick:* is now *Select:*, with room between these buttons and the first site, and those buttons are outlined like the ones of the overview.

## [0.1.0-rc.9]

- A step of an update no longer keeps the page waiting: on hosts that give up on long requests, *Update* showed an empty error page.
- Joomla connector 0.2.3: the button *Set up ThreadCare* after installing is readable in the light scheme. Paired sites need no update for this.

## [0.1.0-rc.8]

- The overview and *Updates* order sites by name without regard to capitals.

## [0.1.0-rc.7]

- WordPress connector 0.3.1: a *Settings* link in the list of plugins, and after the activation a notice that leads there. Paired sites need no update for this.
- Joomla connector 0.2.2: after its first installation it says what is left to do, with a button to its settings. Paired sites need no update for this.

- A title with a button beside it (the overview, *System > Backup*) stands as far from the top as every other title.

## [0.1.0-rc.6]

- *System > Backup*: a connection takes the whole row, its profiles are a table.

## [0.1.0-rc.5]

- *System > Mail* shows the SMTP fields only when SMTP is chosen.
- *System > Backup* is laid out like the overview: a tile per connection with its profiles folded and the sites that use them, *Add a connection* at the top.

## [0.1.0-rc.4]

- The interface says *Automatic updates* where it said *Rules* or *By itself*; the tile of the exceptions is *Per component*, and the schedule links each site's choice to its page.
- The archive of the Joomla connector is named like the WordPress one, `threadcare-connector-joomla-X.Y.Z.zip`; the plugin in it is the same.
- Choosing the backup of a site: the matching profile of ThreadSafe stands first and is preselected, the entries are shorter, profiles of other sites stand last.
- A running update asks for its next step after a pause again, not at once (since 0.1.0-rc.1).
- Adding a site is a button on the overview, no longer an entry of the menu; the tile for it shows only while there is no site.

## [0.1.0-rc.3]

- The connectors are files of their own on the page of a release.
- Joomla's core is not updated on a site paired over `http`: the password for its extraction would be readable on the way. Other updates are not affected.

## [0.1.0-rc.2]

Corrections from the first installation on a real host. An installation of 0.1.0-rc.1 is updated under *System > Update*; a crontab line with the command needs the new one from *System > Cron*.

- Installer: on hosts with `open_basedir` it showed PHP warnings and proposed a home it may not use; it now proposes the `private` directory beside the document root there.
- Installer: its last page only leads to ThreadCare; the setup key and the cron job are explained where they are needed.
- The pages before the login (setup, log in, second factor, recovery codes) stand in the middle of the window, not left of it.
- The crontab command on *System > Cron* only showed the address and did nothing; it is now `threadcare cron run`, which does what a call of the address does.

## [0.1.0-rc.1]

The first release candidate, for trying ThreadCare on a real host. Needs PHP 8.4.

- One overview of the updates of remote Joomla and WordPress sites, read by cron, with mails about what is due.
- Updates by hand or by rule, with a backup through ThreadSafe before them and a check of the site after them.
- A schedule of the update windows of all sites, and all pending updates on one page.
- Installation with `threadcare-install.php`: upload one file and open it.
- Updates of ThreadCare itself under *System > Update* or with `threadcare self-update`, with the way back to the previous release.
- The connectors for the sites are in the package: Joomla 0.2.1, WordPress 0.3.0.

Check a download against `SHA256SUMS`. Keep a copy of `data/` while this is a release candidate.

## Development before the first release

- Joomla connector 0.2.1: only a Super User sees the pairing string and changes the connector's settings. Install it anew on Joomla sites.
- WordPress connector 0.2.0: also sees the updates of plugins that look for them only in the backend. Install it anew on WordPress sites.
- *Read all* in the overview reads every site at once.
- Icons in the menu, and the menu folds to them; the choice is kept per browser.
- A logo of its own, in the menu and as the favicon (.design/).
- Colours of the states and the badges easier to tell apart, contrasts raised.
- A switch Auto / Light / Dark in the menu.
- The cron part of "System" with a crontab line, the command and Copy buttons (the first script of ThreadCare).
- Mail and cron are parts of one page "System".
- A site can be renamed and paired again.
- The page of a site in tiles, like the overview.
- The web interface in the style of ThreadSafe: menu on the left, figures, a filter and one tile for each site, a page for the cron address.
- A hint about newer PHP releases, from php.net.
- Development: the stack behind the local proxy (threadcare.localhost), demo sites in every state (tests/stack/demo.sh).
- Phase 1, work package 8: the proof of stage 1 in the stack, INSTALL.md, docs/WEB.md.
- Phase 1, work package 7: mail by SMTP or `mail()`, the summary and the alarm.
- Phase 1, work package 6: the web interface with password and second factor, overview and site page.
- Phase 1, work package 5: the cron address, reading the due sites in steps.
- Phase 1, work package 4: sites, reading their inventories, sorting updates, command line.
- Phase 1, work package 3: the WordPress connector with `inventory`.
- Phase 1, work package 2: the Joomla connector with `inventory`.
- Phase 1, work package 1: the connector protocol (signature, pairing, inventory).
- Project set up: concept, repository layout, Docker development stack.
- Phase 0, spike 1: Panopticon is not continued by anybody.
- Phase 0, spike 2: Joomla 5 and 6 can be read and updated from a plugin.
- Phase 0, spike 3: WordPress can be read and updated from a plugin.
- Phase 0, spike 5: how a half-finished update looks and how it is recognised.
