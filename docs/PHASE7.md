# Stage 7: updates whose package cannot be had

Status: planned and built (2026-12-25), with the decisions of section 6. All five packages are built; the try on a real site (package 5) is still to come.

ThreadCare says beforehand that an offered update cannot be downloaded, instead of finding it out in a run.

## 1. What there is

An update whose download fails is *skipped*, not *failed*: the run goes on, and the rules do not take that version again ([stage 3](PHASE3.md), 2.3). ThreadCare knows such a failure by the words of the message (`Runner::DOWNLOAD`). The WordPress connector adds words of its own since 0.3.2; the Joomla connector passes on Joomla's messages, which are in the language of the site, so a failed download there may stop the run. Not tried.

Before a run nothing is known: such an update is counted like any other, and a run makes a backup for it.

## 2. Done when

- An update that cannot be had is listed with *no package (licence or download key?)* wherever pending updates are listed.
- No rule takes it, so it causes no backup by itself. By hand it can still be chosen, with a warning.
- It is counted apart from the updates that can be installed, on the overview and in the mail.
- Once the key or licence is in order, the next reading makes it an ordinary update; nothing has to be reset in ThreadCare.
- On a Joomla site in another language than English a failed download is skipped, not failed.

| In | Out |
|---|---|
| Joomla: a download key that Joomla knows about and that is empty | keys added only by a vendor's own installer plugin, wrong or expired keys |
| WordPress: an offer without a package address | a package address that answers with an error |
| the failed download recognised in every language (Joomla) | ThreadCare storing, showing or entering keys |

What stays out is still handled by the skip of section 1.

## 3. Design

### 3.1 The inventory

A component may carry `"obtainable": false`. A missing field means true, and the field is sent only when false. The protocol number stays: an older ThreadCare reads only the fields it knows, so it takes a newer connector as before; an older connector sends nothing, and everything behaves as before.

### 3.2 What the connectors look at

- **Joomla:** the rule of Joomla's own update list: `InstallerHelper::getDownloadKey()` says the extension supports a key and has no valid one. It needs the `extra_query` of the update site beside the extension. The key itself never leaves the site.
- **WordPress:** the `package` of the offer in the `update_plugins` and `update_themes` transients is empty.
- The core and translations are always taken as obtainable.

### 3.3 The failed download on Joomla

Joomla queues `COM_INSTALLER_PACKAGE_DOWNLOAD_FAILED` with the address filled in. The connector compares the queued messages with that text of the loaded language, up to the placeholder, and adds `The package could not be downloaded.`, as the WordPress connector does. Addresses in messages are already cut down to their host (`Addresses::shorten`), so the download key does not travel with them.

### 3.4 ThreadCare

- `Component` carries the flag; a stored inventory keeps it.
- The planner gets a verdict of its own for it, ahead of the rules' other reasons.
- The choice by hand shows it with a warning; chosen there, it runs like any other. A run by rule checks again after its fresh reading and skips it with the reason.
- Counts (tile, pending page, mail, command line) name it apart: `2 patch, 1 without package`.

## 4. Work packages

1. **The flag.** Protocol, store, lists and counts, command line; unit tests, with an inventory from an older connector.
2. **Runs.** Planner, choice by hand, runner; unit tests.
3. **WordPress connector.** The flag; a stack test with the plugin of spike 4 without a package.
4. **Joomla connector.** The flag, and 3.3; stack tests with the extension of spike 4, without a key, with a key, and with the site in German. It was tried on Joomla 6 only, and on Joomla 5, which asks for another kind of object in that check, the connector failed (0.4.1 and 0.4.2); `tests/stack/update-test-joomla.sh` has the two cases on every Joomla version since 0.4.3.
5. **Proof and documentation.** WEB.md, CONNECTOR.md, CHANGELOG.md, AGENTS.md; a try on a real site.

Both connectors get a new version and have to reach the sites by their own update.

## 5. Risks

- An extension declares a download key and gets it by another way (an installer plugin of the vendor). It would be marked although it installs: the rules leave it, and it is updated by hand.
- A WordPress updater that fills the package address only during the update would be marked too. Not seen; not examined.

## 6. Decisions (2026-12-25)

1. **By hand:** selectable, with a warning. This also covers the risks of section 5.
2. **Mail:** named in the summary only.
