# Stage 9: is somebody working on a site?

Status: planned (2026-12-28), with the decisions of section 7. Packages 0 (the spike, section 8) to 5 are built; the proof and a try on real sites (package 6) are still to come.

Before an update, or before work ThreadCare knows nothing about (a restart of the server), one look says whether an editor or administrator is at work on a site.

## 1. What there is

Joomla shows logged-in users on the dashboard of each site; WordPress shows nothing without a plugin for it. Either way every site has to be visited. ThreadCare reads what is installed, not who is there.

## 2. Done when

- A page lists all sites and, after *Check now*, says for each: nobody, somebody (how many, last seen), or **unknown**. A site that does not answer, or whose connector is too old, is unknown, never free. Above the list: whether all are free.
- The page of a site and the confirmation before an update by hand say the same for that site. It is a warning; the update can still be started.
- The rules do not start a run while somebody is at work; they try again with the next call of the cron address, within the window.
- `bin/threadcare presence` answers the same, with an exit code a script can use: 0 all free, 1 somebody at work, 2 something unknown.

| In | Out |
|---|---|
| people who may change content or settings, wherever on the site they are | logged-in visitors, forum members |
| how many, and when last seen | names, addresses, what they are doing |
| asked when somebody looks, or before a run of the rules | a history, statistics, mails about presence |
| | ThreadCare locking a site, logging people out, restarting anything |

## 3. Design

### 3.1 A call of its own

`presence`, beside `inventory`: the last reading can be hours old, and this answer is worthless then. The answer:

```json
{"protocol": 1, "active": 2, "last": 1798450000, "within": 900}
```

`active`: people seen within the last `within` seconds; `last`: the latest time one of them was seen, or null. The protocol number stays: an older connector answers an unknown call with "not found", as with `update` before, and ThreadCare shows *unknown*. Nothing is kept on ThreadCare's side.

### 3.2 Who counts

- **WordPress:** users with `edit_posts` or `manage_options`.
- **Joomla:** users who may log in to the backend, or may edit or create content.

### 3.3 Where the connectors get it

- **Joomla:** its own session table (user, time), as the dashboard does.
- **WordPress** keeps no time of last activity. The connector notes it on requests of the users of 3.2, at most once a minute, one value per user, and drops values older than a day. It is the first thing the connector does outside a call of ThreadCare.

An open tab is not work, except where something is being edited in it. What counts, after the spike (section 8):

- **Joomla:** the time of the session as it is. What keeps an unused tab alive runs on forms, not on the dashboard or in lists.
- **WordPress:** pages loaded by these users; heartbeat requests only where they say that the window has the focus (`has_focus`); and posts whose edit lock WordPress has refreshed within its 150 s.

### 3.4 ThreadCare

- **Pages:** an entry *Presence* in the menu; a line with *Check now* on the page of a site; the warning on the confirmation. The sites are asked one after the other with a short time limit (10 s), within the time of one request; a site not reached is unknown. Nothing is kept, so there is no going on where it stopped as with *Read all*.
- **Rules:** `Autopilot` asks only when it is about to start a run. Somebody at work: no run now, noted once per window in the activity. An answer that cannot be had does **not** hold the run back. An update that ends a known vulnerability waits too. After three windows in which a site was held back, one mail says so.
- **Runs already going** are not stopped.

## 4. Limits

"At work" means a request within the last 15 minutes. Somebody who types for longer without the editor saving can be missed, and somebody who has just left still counts. The pages say so: the answer lowers the risk and does not remove it.

## 5. Work packages

0. **Spike.** On the test sites: does the Joomla session table show backend and frontend users reliably, with each session handler? Which requests of an idle tab arrive in Joomla and WordPress, and can they be told apart from work? Its results may change 3.3.
1. **Protocol and ThreadCare's client.** The call, its classes in `satellites/shared/` (PHP 7.4), *unknown* for old connectors; command line; unit tests.
2. **WordPress connector.** Noting and answering; stack test: an editor who was there, a subscriber, an idle tab.
3. **Joomla connector.** Answering; the same stack test.
4. **Web.** The page, the line on a site's page, the warning on the confirmation.
5. **Rules.** Holding back; unit and stack tests.
6. **Proof and documentation.** WEB.md, CONNECTOR.md, INSTALL.md, CHANGELOG.md, AGENTS.md; a try on real sites.

Both connectors get a new version.

## 6. Risks

- WordPress: the connector now runs on ordinary requests. It must stay cheap and must never break a page.
- A cache or security plugin may answer or block requests so that activity is missed.
- Times of users are personal data on the site, though they stay there. The connector's readme says what is noted.

## 7. Decisions (2026-12-28)

1. **"At work"** is a request within the last 15 minutes, not configurable.
2. **A site that cannot say** does not hold a run of the rules back: otherwise an old connector would stop automatic updates. On the pages it stays unknown.
3. **Updates that end a known vulnerability** wait too, within the window.
4. **A site where somebody is always there:** no forced run; after three windows held back, one mail.
5. **No switch per site:** holding back is on with the rules.

## 8. The spike (2026-12-28)

**Joomla 6, measured** on the test site:

- The session table shows a login in the backend (`client_id` 1) and one in the frontend (`client_id` 0), with the time of the last request.
- A request of the keep-alive (`com_ajax`) sets that time anew, so it cannot be told from work.
- With the session handler `filesystem` the backend login still appears in the table (`session_metadata`, on by default). The frontend was not tried with that handler.

**Joomla 6, read:** the keep-alive script is used by edit forms, and by some settings and tool pages (configuration, media, templates); not by the dashboard or the lists. An idle settings page therefore counts as work. That is accepted.

**WordPress 7, read** in its source, not measured in a browser:

- The heartbeat runs on the pages of the backend and sends `has_focus` and `screen_id`.
- Without mouse or keyboard for 5 minutes it takes the window as unfocused; after 10 minutes it stops, after 60 where stopping is off, as in the post editor.
- An open editor refreshes the meta value `_edit_lock` of its post (time and user). This is kept by WordPress itself, without the connector.

Not looked at: Joomla 5, older WordPress, the block editor's own saving requests, a session lifetime below 15 minutes, and cache or security plugins. Packages 2 and 3 try these in their stack tests as far as the test sites allow.
