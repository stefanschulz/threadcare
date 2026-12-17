# Changelog

## Unreleased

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
