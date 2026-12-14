# Phase 1 - Overview and mails, read only (stage 1)

Status: **built (2026-12-13), all eight work packages.** Proof: `tests/Integration/WebTest.php` runs the "done when" of section 1 with the six test sites of the stack and one that does not exist. In use with a real site since 2026-12-14. Afterwards, not part of the eight packages: the design of the web interface ([WEB.md](WEB.md)) with a hint about newer PHP releases. The decisions of section 7 are settled.

## 1. Goal

One table over all sites with their pending updates, and a summary by e-mail. ThreadCare changes nothing on a site.

**Done when:** the test sites (six with the two for the oldest versions) are paired; a single cron address, with no other help, reads their inventories when they are due; the web interface shows them behind a login with a second factor; a summary mail arrives in Mailpit; and a site that does not answer is shown as such, not as up to date.

## 2. What can be taken from elsewhere

| Part | Source | State |
|---|---|---|
| Signed requests, nonce, replay store | ThreadSafe `src/Web/AgentSignature.php`, `AgentReplayStore.php` | copy and adapt |
| Pairing | ThreadSafe `src/Web/AgentPairing.php` | copy and adapt |
| Login, second factor, recovery codes, QR code | ThreadSafe `src/Auth/`, `src/Admin/` | copy `Totp`, `Base32`, `RecoveryCodes`, `TwoFactorStore`, `QrCode`; no passkeys in this phase |
| Cron trigger and schedule | ThreadSafe `src/Schedule/`, `src/App/TriggerService.php` | copy what is needed |
| Connector packaging | ThreadSafe `satellites/` | as a model |
| Reading inventories | spikes 2 and 3 ([PHASE0.md](PHASE0.md)) | rewrite, do not copy the throw-away code |
| Mail | none, ThreadSafe sends none | new |

## 3. Design

### 3.1 Connector

One call, `inventory`, signed like a request to a ThreadSafe agent, with a version number of the protocol in every answer. Off until paired. A wrong or missing signature gets "not found". There is no `update` and no `status` in this phase: the code that changes a site does not exist yet.

The answer:

| Field | Content |
|---|---|
| `protocol`, `connector` | versions |
| `system` | `joomla` or `wordpress`, its version, PHP, `memory_limit`, `max_execution_time` |
| `components` | per component: kind (core, extension or plugin, theme, translation), id, name, installed version, offered version or none, enabled |
| `checkedAt` | when the site last asked its update sources successfully |
| `problems` | update sources that failed |

An offered version counts only if it is newer than the installed one (spike 2: Joomla still listed an installed version); translations are the exception. The protocol is described in [CONNECTOR.md](CONNECTOR.md).

### 3.2 ThreadCare

- **Sites:** name, address, connector secret, check text for later. One file per site under `data/`.
- **Collecting:** a due inventory is one step, one site per step. The cron address does steps until its time is used up. A site is read every 12 hours, one that failed again after an hour. A call takes at most 50 s (less if PHP allows less), starts a further step only while half of that is left, and notes a site as tried before reading it, so that a site at which the server ends the call does not block the others.
- **Classification:** patch, minor, major, unknown, per system (CONCEPT 6). Shown only; no rules act in this phase.
- **State of a site:** fresh, stale (older than a set age), unreachable, or refused (signature, version). Only *fresh* can read as "up to date".
- **Web interface:** login with a second factor; the overview table; a page per site; add and remove a site; "read now". One administrator. The password is set on the first visit, which asks for a key from a file in the data directory, or with `threadcare admin password`. The second factor (TOTP with recovery codes) is not optional: after the password nothing else is open until it is set up. Addresses are relative (`?page=...`), so no rewriting and no fixed directory is needed; there is no script.
- **Mail:** the summary (daily or weekly, sent also when there is nothing to report) and one mail when a site stops answering. A site has stopped answering when a second attempt in a row failed. Mails go out from the cron address, the summary only once every due site was read, and a mail that failed is tried again with a later call. Set up in the web interface, kept in `data/mail.json`; SMTP (STARTTLS or TLS; a login never unencrypted) or `mail()`.

## 4. Work packages

| # | Content | Proof |
|---|---|---|
| 1 | Protocol: signature, replay store, pairing string, inventory format (`docs/CONNECTOR.md`) | unit tests with fixed vectors |
| 2 | Joomla connector with `inventory` | both Joomla test sites |
| 3 | WordPress connector with `inventory` | both WordPress test sites |
| 4 | Site store, client, classification, command line (`site add`, `list`, `check`) | unit tests; the four test sites |
| 5 | Cron address and collecting in steps | stack test with 5 s and 64 MB |
| 6 | Web interface: login, second factor, overview, site page | stack test; checked in the browser |
| 7 | Mail: SMTP and `mail()`, summary and alarm | Mailpit |
| 8 | Stack proof from an empty data directory, documentation (`INSTALL.md`, `docs/WEB.md`) | the "done when" of section 1 |

The order is the order of work. After package 4 ThreadCare is usable from the command line.

The open point of the stack is settled: the sites answer signed requests under the name of their service, although they were installed as `localhost:<port>` ([tests/stack/README.md](../tests/stack/README.md)).

## 5. Tests

Unit tests for signature, replay, classification, site states and the text of the mails. Integration tests in the Docker stack for both connectors and the cron path. Package 2 and 3 also test that an unpaired connector and a wrong signature answer "not found".

## 6. Risks

| Risk | Answer |
|---|---|
| Asking the update sources takes longer than a web request allows | The connector answers with what the system has cached and `checkedAt`; refreshing is bounded (spikes: about 1 s with few extensions, not measured with many) |
| Old PHP on real sites | Decision 3; the spikes ran on PHP 8.3 and 8.4 only, so older versions need test sites of their own |
| A firewall on a real host blocks the call | Shown as refused with the answer's status; documented |
| The inventory format changes later | Version number from the start |

## 7. Decisions

### 7.1 Settled

- Read only: no code that updates in this phase (CONCEPT 10).
- Project language English, layout as ThreadSafe.
- License: GPL-3.0-or-later.
- Storage: files, as ThreadSafe. Stage 1 keeps the last inventory per site, no history that needs queries.
- Oldest versions for the connectors: Joomla 5 and 6 on PHP 8.1; WordPress 6.0 on PHP 7.4. Older real sites would change this. Not yet tested below PHP 8.3, so packages 2 and 3 add test sites for the floor.
- Mail: SMTP, with `mail()` as the simple choice.
