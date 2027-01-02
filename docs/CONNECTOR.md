# The connector protocol, version 1

How ThreadCare talks to the update connector on a site. The code of both sides is in [satellites/shared/](../satellites/shared/) and runs on PHP 7.4 and newer. Both connectors are built (sections 6 and 7).

## 1. Pairing

The connector is off until the administrator of the site switches pairing on. It then makes a secret of 32 random bytes (64 hex digits) and shows a **pairing string**, which is pasted into ThreadCare:

```
tc1:<base64url of {"v":1,"url":"<address of the connector>","secret":"<secret>","fp":"<fingerprint>"}>
```

The fingerprint (16 hex digits of a hash of the secret, in groups of four) is shown on both sides to be compared. The string holds the secret: it is not logged, and the connector shows it only to an administrator. A new pairing replaces the secret; the old one stops working at once.

## 2. A request

`POST` to the address of the connector, with a JSON body `{"call":"inventory"}` and three headers:

| Header | Content |
|---|---|
| `X-ThreadCare-Time` | Unix time in seconds |
| `X-ThreadCare-Nonce` | 16 to 64 characters of `A-Z a-z 0-9 _ -`, never used twice |
| `X-ThreadCare-Signature` | base64url (no padding) of HMAC-SHA256, keyed with the 64 characters of the secret, over the text below |

The signed text is these six lines, joined by a line feed:

```
TC1
POST
<path and query as requested, for example /index.php?threadcare=1>
<time>
<nonce>
<SHA-256 of the body, hex>
```

The connector refuses a request whose signature is wrong, whose time differs from its own by more than 120 seconds, or whose nonce it has seen. It answers every refused request, and every request while it is not paired, with its system's plain **404**. A nonce store that cannot be written refuses everything.

## 3. The call `inventory`

It changes nothing on the site except the caches of the system's update check (`update` and `status`: section 3a). The answer is `200` with `application/json`:

| Field | Type | Content |
|---|---|---|
| `protocol` | int | `1` |
| `connector` | string | version of the connector |
| `system` | string | `joomla` or `wordpress` |
| `version`, `php` | string | versions of the system and of PHP |
| `memoryLimit` | int | bytes, `-1` for no limit |
| `maxExecutionTime` | int | seconds, `0` for no limit |
| `components` | list, at most 5000 | see below |
| `checkedAt` | int or null | when the site last asked its update sources successfully |
| `problems` | list of strings | update sources that failed |
| `allows` | string, optional | `report`, `small` or `everything`: what the administrator of the site lets ThreadCare do. Without it the connector cannot update; any other value counts as `report` |
| `automatic` | bool, optional | whether the system still updates by itself |
| `backend` | string, optional | path at which the connector answers as part of the backend (WordPress 0.2.0 and newer, section 7) |

A component:

| Field | Content |
|---|---|
| `kind` | `core`, `extension` (Joomla), `plugin` (WordPress), `theme`, `translation` |
| `id` | unique within the kind on this site, and what a later `update` will name |
| `name` | for people; on Joomla the English name, also where the manifest has a key of a language file (from connector 0.5.0) |
| `installed` | installed version |
| `offered` | the version the system offers, or null |
| `enabled` | whether it is active |
| `obtainable` | only sent when `false`: an update is offered, but its package cannot be had |
| `package` | on Joomla, the `id` of the package it came with; only sent where there is one (from connector 0.6.0) |

An offer that is not newer than the installed version counts as none. Translations are the exception: they are renewed under the same version.

`obtainable` is false where the system would have nothing to download, mostly for want of a licence or download key (from Joomla connector 0.4.0 and WordPress connector 0.6.0). The key itself never leaves the site. The core and translations are always taken as obtainable, and so is everything from an older connector.

`package` names another component of the same inventory, of the extensions that are reported: a package of Joomla's own is not named. WordPress sends none.

## 3a. The calls `update` and `status`

The Joomla connector from 0.2.0 on and the WordPress connector from 0.3.0 on answer them. An older connector answers them as it answers every unknown call, with "not found", and sends no `allows`. The number of the protocol stays: nothing is misread.

```
{"call":"update","job":"<16 to 64 of A-Za-z0-9_->","kind":"plugin","id":"akismet/akismet.php","from":"5.3","to":"5.4"}
{"call":"status","job":"<the same>"}
```

`kind` and `id` are those of the component in the inventory, `from` its installed and `to` its offered version. Both calls are answered with the job (`200`):

| Field | Type | Content |
|---|---|---|
| `protocol` | int | `1` |
| `job`, `kind`, `id`, `from`, `to` | string | as asked |
| `state` | string | `running`, `done`, `failed`, or `refused`: nothing was changed |
| `step` | string | what is being done, for a job of several steps |
| `started`, `finished` | int, int or null | by the clock of the site |
| `version` | string or null | the installed version, read again at the end |
| `messages` | list of strings, at most 50 | what the updater said, and why a job was refused |
| `handover` | object of strings, optional | what a job of several steps needs next; gone when the job ends |

**Joomla itself** (`kind` `core`, `id` `joomla`) takes three steps:

1. `update` fetches and checks the package and writes Joomla's `update.php`. The job stays `running` with `step` `extract` and `handover.password`, the one-time password of that file (and `handover.package`, the file name).
2. ThreadCare unpacks it with `administrator/components/com_joomlaupdate/extract.php` next to the paired address (`startExtract`, `stepExtract` until done, `finalizeUpdate`), as Joomla's automated update does it (`src/Remote/JoomlaExtraction.php`). The site gives no address.
3. `status` then runs the new code: database changes and clean-up. Asked earlier, it answers `running` and does nothing; after an hour without extraction the job fails and `update.php` is removed.

- An update of an extension, plugin or theme is done when the system reports success and at least the offered version is installed: the system asks its update server again when it installs, which may have a newer one by then. The limit of *small updates* is checked against the offered version.
- A job id runs once. `update` with a known id only answers what became of it.
- One job runs at a time. A job without an end stays `running`; after an hour it no longer keeps others from starting. ThreadCare counts an update that did not report its end as failed.
- `status` runs the next step of a job that has several. A `status` for an unknown id is answered as `refused`, with `id` `unknown`.
- **The order of `update`:** the job is noted first (`running`, `step` `prepare`), then the site searches for updates, which can take longer than a server lets a request last; asked meanwhile, the site knows the job. After the search the job goes on, or ends as `refused` where something speaks against it. A request that dies during the search leaves the job `refused`: nothing was changed. Joomla connectors before 0.4.2 and WordPress connectors before 0.6.2 note the job only after the search; ThreadCare therefore takes *no such job* for *not yet*, asks for five minutes, and then settles it by what the site shows, after the check that follows every update.
- **The site sets the limit:** with `small`, only patch and minor updates run; what cannot be classified waits, like a major update. The site classifies with the same code as ThreadCare (`satellites/shared/Classification.php`).

## 3b. The call `presence`

`{"call":"presence"}` asks who is at work on the site, now ([stage 9](PHASE9.md)). It changes nothing. The answer is `200` with `application/json`:

| Field | Type | Content |
|---|---|---|
| `protocol` | int | `1` |
| `active` | int | editors and administrators seen within the last `within` seconds |
| `last` | int or null | when one of them was seen last, by the clock of the site |
| `within` | int | seconds, above 0 |

No names and no addresses. An answer that does not have this shape is refused, so that nothing can read as "nobody there" by mistake; a connector that does not know the call answers as it does to any unknown one, and the site is then *unknown* to ThreadCare. The WordPress connector answers it from 0.7.0, the Joomla connector from 0.5.0. Who counts and what counts as work is each connector's matter (sections 6 and 7).

## 4. What is not protected

The answer is not signed: it relies on HTTPS. ThreadCare checks its content and treats every text in it as untrusted. Over plain HTTP the list of a site's versions can be read and forged on the way; HTTP is meant for local test sites only. A core update of Joomla would send the password of `extract.php` in clear, in the answer and in every call of that file, which nothing else protects: ThreadCare refuses it for a site paired with `http://`.

## 5. Changes of the protocol

A change that an older side would misread raises the number. ThreadCare shows a site with another number as refused.

## 6. The Joomla connector

`satellites/joomla/plg_system_threadcare/`, a system plugin for Joomla 5 and 6 on PHP 8.1 and newer. `php tools/build-connector.php joomla` builds the archive in `dist/`. Install it, open the plugin, set *Pairing* to Yes, enable it and save; then copy the pairing string. Setting *Pairing* to No and saving deletes the secret.

- After its first installation the plugin says what is left to do, with a button to its settings (from 0.2.2, `script.php`).
- Only a Super User sees the pairing string and changes *Pairing* and *ThreadCare may*, from 0.2.1 on. Joomla lets the group *Administrator* edit plugins; for them the settings keep their stored values (also while the plugin is disabled, as the check sits in the form fields). Proof: `tests/stack/joomla-superuser-test.sh`.
- Address: `<site>/index.php?threadcare=1`. It is meant to answer while the site is offline, too (not tested).
- The secret and the seen nonces lie in the plugin's `data/` directory, the secret in a PHP file that shows nothing when fetched.
- Extensions that come with Joomla are left out: they are updated with the core. Templates are reported as `theme`, language packs as `extension`.
- The search for updates is taken from Joomla's cache if it is less than an hour old.
- *ThreadCare may* is *Report only* unless the administrator changes it, also after updating the connector. The other choices are *small updates* (patch and minor) and *every update*.
- An extension or template is updated with Joomla's own updater (`com_installer`), from the update server it already has. It is refused where PHP allows less than 64 MB or 30 s. Joomla itself needs 128 MB; its package is downloaded from the update server Joomla uses.
- An update is marked as not obtainable by the rule of Joomla's own update list: the extension takes a download key and its update site has none. An extension that gets its key by another way, such as an installer plugin of its vendor, is marked too.
- When Joomla cannot download a package, the connector adds `The package could not be downloaded.` to the messages, whatever the language of the site.
- Jobs lie in the plugin's `data/jobs/`.

A system plugin that fails to load takes the whole site with it, and the command line installer too: a first build did that on Joomla 5.2. Every supported version therefore has a test site, and the tests ask for the front page with the connector enabled.

- **`presence`** (from 0.5.0) reads Joomla's session table, as the dashboard does, and notes nothing itself. It counts users seen within 15 minutes who may log in to the backend or may create or edit content in `com_content`, in the backend or the frontend. A page that keeps its session alive (edit forms, some settings pages) counts while it is open. Where Joomla keeps no table (another session handler and session metadata switched off) the connector answers with status 501 instead of "nobody".

## 7. The WordPress connector

`satellites/wordpress/threadcare-connector/`, a plugin for WordPress 6.0 and newer on PHP 7.4 and newer. `php tools/build-connector.php wordpress` builds the archive in `dist/`. Install and activate it, open *Settings > ThreadCare*, switch pairing on and copy the pairing string. Switching pairing off deletes the secret; so does deleting the plugin.

- The list of plugins has a *Settings* link, and the first backend page after the activation says what is left to do while the site is not paired (from 0.3.1).
- ThreadCare says on the tile of a site when its connector is older than the one of its release. It takes the newer of the version the connector names and the one the system lists as installed: right after an update of the connector, PHP can still run the old code from its cache of compiled files. A connector is installed by hand the first time and is not part of an update of ThreadCare. From Joomla connector 0.3.0 and WordPress connector 0.4.0 they name an update address of their own, `https://www.the-loom.de/extensions/threadcare/` (`joomla/update.xml`, `wordpress/update.json`), so that the site's own updater, and with it ThreadCare, finds new versions. Extendant, the website's component, makes those files from the attachments of a release; `extendant.json` among them says which archive is which, and gives each connector's name and description in plain words, for the sites' update lists. The addresses must not change any more. From WordPress connector 0.5.0 the plugin also answers "View details", and installs an update of itself only if the download matches the `sha256` of `update.json`; Joomla checks the sum of `update.xml` on its own.

So for a release: the version of a connector goes up with every change of it, and its section of `CHANGELOG.md` begins with a short summary before the first `###` heading, which is all the website shows. An update of a connector through ThreadCare itself, which replaces the code that runs the update, worked on the Joomla 6 and WordPress 7 test sites and kept the pairing (Joomla connector 0.2.9 to 0.3.0, WordPress connector 0.3.9 to 0.4.0); not tried on Joomla 5, on older WordPress, or with a ThreadSafe backup before it.
- A plugin or theme update is marked as not obtainable when its offer has an empty `package`.
- Messages of a job and the problems of an inventory carry only the host of an address, as a download key or licence can be part of it (`satellites/shared/Addresses.php`). The connector does it, and ThreadCare does it again with what it receives.
- Address: `<site>/?threadcare=1`. A refused request gets the theme's own "not found" page.
- The secret is the option `threadcare_secret` (an update of the plugin replaces its directory); the seen nonces lie in `wp-content/uploads/threadcare/`.
- The core has up to two entries: `wordpress` with the newest release of the installed branch (6.9.x), and `wordpress-major` with the newest release of all, if that is another one.
- The same calls are answered at `<site>/wp-admin/admin-ajax.php?action=threadcare`, named in `backend`. There `is_admin()` is true from the start, so updaters that load only in the backend are seen. A refused request gets what WordPress answers to an unknown action (400, `0`). ThreadCare uses the path only on the scheme, host and port it is paired with, reads there once it knows it, and falls back to the paired address where it does not answer, saying so in the problems. Where a plugin ends the request before the answer, a paired caller is told where (the hook or the last file, and the folder).
- WordPress is asked for updates only as often as it asks itself; what it answered last is reported, with `checkedAt`. In the backend, a search for plugins and themes that was not made by such a request, or is older than an hour, is made anew.
- `problems` lists failed requests to `api.wordpress.org`. Update checks of paid plugins with their own servers are not watched. A plugin whose updater asks for a logged-in user is still not seen (docs/PHASE0.md, spike 4).
- *Settings > ThreadCare* also sets what ThreadCare may do; *Report only* unless changed, also after updating the connector.
- Updates run with WordPress's own upgraders, also in the backend. Before one, the search for plugins and themes is made anew, so that a changed download key is taken up. Refused where WordPress may not write its files directly, or PHP allows less than 64 MB or 30 s.
- After any update WordPress installs pending translations by itself; a translation job asked for afterwards is refused, as it is no longer offered.
- **WordPress itself** (`kind` `core`, `id` `wordpress` or `wordpress-major`) takes two steps: `update` replaces the files and leaves the job `running` with `step` `database`; `status` then brings the database up to the new code.
- **`presence`** (from 0.7.0) counts users with `edit_posts` or `manage_options`, within 15 minutes. While pairing is on, the connector notes for each the time of the last page of the backend or the front, at most once a minute (user meta `threadcare_seen`, dropped on logout, after a day and on uninstall). Of the requests in the background only the heartbeat of a focused window counts; a post whose edit lock was refreshed within 150 s counts too. Work through the REST API or XML-RPC alone, as by an app, is not seen.
- Jobs lie in `wp-content/uploads/threadcare/jobs/`.
- Must-use plugins and drop-ins are not reported. A multisite is not tested.
