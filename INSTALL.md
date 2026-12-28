# Installing ThreadCare

ThreadCare shows the pending updates of your Joomla and WordPress sites, mails a summary and tells of known vulnerabilities, and installs updates, by hand or by rule, on the sites that allow it (docs/WEB.md), with a backup by ThreadSafe before them if you have one.

## What you need

- A web host with PHP 8.4 or newer and the extensions `json`, `mbstring`, `openssl` and `zlib`, reachable by HTTPS. Outgoing connections to your sites must be allowed; to www.php.net too, if you want the hints about newer PHP versions, and to euvdservices.enisa.europa.eu (and services.nvd.nist.gov, if chosen) for the known vulnerabilities; to api.github.com and github.com for new versions of ThreadCare.
- Something that calls one address every few minutes: a cron job of the host or a cron service.
- Sites with Joomla 5 or 6 on PHP 8.1 or newer, or WordPress 6.0 or newer on PHP 7.4 or newer.

## 1. ThreadCare

### From a release (the usual way)

A release, on the releases page of the repository, has among its files `threadcare-install.php` (the installer), `threadcare-X.Y.Z.zip` with its signature (the same program, for updates), the two connectors and `SHA256SUMS`. To install, you need the installer; later releases the installation can fetch itself (section 7).

1. Make an empty directory that the web server serves as a (sub)domain, and upload `threadcare-install.php` into it. Hosting panels often put an `index.html` of their own there: delete it. If you want, check its SHA-256 against `SHA256SUMS` before.
2. Open `https://<your address>/threadcare-install.php`. The installer makes a file `threadcare-install-key.php` next to itself and asks for the key in it: read the file by FTP or with the file manager of the host. Only someone with access to the files can go on.
3. It shows what the host allows (the same checks as `php bin/threadcare doctor`) and where the **home** will be: the directory that holds the program, the data and the updates. That is `threadcare-home` next to the document root if the host lets it write there, or in the directory `private` there, which many hosting panels have (and where PHP is often allowed to write, though not beside it: `open_basedir`). Either is best: nothing of ThreadCare but one small `index.php` is then reachable by address. Otherwise the home lies inside the document root, and the installer proves that `data/` cannot be fetched before it unpacks anything, and refuses if it can. Give a full path if you want another place.
4. *Install* unpacks the release in steps, each short enough for hosts that end a script after a few seconds, and carries on by itself. At the end it removes itself and its key file (if it cannot, it says which to remove), and says whether the address answers.
5. Open the address. The first visit asks for the key in `<home>/data/setup-key.php` (read it the same way) and for a password of at least 10 characters.
6. Log in and set up the second factor with an authenticator app. **Keep the recovery codes.**

The document root holds only `index.php` and an `.htaccess` after this. The installer does not overwrite a site: the directory must have no `index.php`, `index.html` or `.htaccess` of its own. The installer needs PHP 8.4 itself; on an older PHP it ends with a PHP syntax error.

With a shell, the password can be set there instead, as the same user as the web server: `php <home>/bin/threadcare admin password`. `php <home>/bin/threadcare doctor` tells what the host allows.

### A passkey (optional)

Under *System > Sign-in* a passkey can be added: a phone, a password manager or the computer's own. It logs in without password and code, which stay as they are. It needs HTTPS and a host name ([docs/WEB.md](docs/WEB.md), *Passkeys*).

If a device with a passkey is lost, remove that passkey there. **If someone else may have been in,** a new password is not enough, since they may have added a passkey of their own: run `php <home>/bin/threadcare admin password` **and** `php <home>/bin/threadcare admin passkey remove-all`.

### From a clone

For developers and for hosts with a shell and Composer:

```bash
composer install --no-dev
```

Point the document root of a (sub)domain at `public/`. If the host does not allow that, the shipped `.htaccess` files (Apache) keep everything but `public/` closed; check that `<address>/data/account.json` cannot be fetched. The web server must be able to write to `data/`; `THREADCARE_DATA` puts it elsewhere. The first visit works as above. A clone is updated with `git pull` and `composer install --no-dev`, not by *System > Update*.

## 2. Regular reading

The page *System*, part *Cron*, shows the address `…/cron/<secret>`. Let a cron job or a cron service call it every 5 to 15 minutes, for example:

```bash
*/10 * * * * curl -fsS https://care.example.org/cron/<secret> >/dev/null
```

If the server does not rewrite addresses, use `…/index.php?cron=<secret>`. Keep the address secret. If the host has a crontab, `php <home>/bin/threadcare cron run` does the same without the address (run it as the user of the web server, with PHP 8.4); the page shows the line. It names `<home>/bin/threadcare`, which stays the same when ThreadCare is updated.

A server that cannot resolve its own name (`curl` says it could not resolve the host) needs an entry for it in `/etc/hosts`, or the command instead of the address. The same holds for the check of a new version (section 7): without the entry, tick *Do not start the new version to check it*.

## 3. Connectors on the sites

The connectors are not part of an update of ThreadCare. Each is installed once by hand; later versions the site finds itself, like the update of any extension or plugin, so ThreadCare lists them and can install them where the site allows it (Joomla connector 0.3.0 and WordPress connector 0.4.0 or newer). For the first installation, download the two archives from the page of the release: `threadcare-connector-joomla-*.zip` for Joomla and `threadcare-connector-wordpress-*.zip` for WordPress. They are also inside `threadcare-X.Y.Z.zip` and on the host in `<home>/releases/X.Y.Z/connectors/`. A clone builds them with `php tools/build-connector.php joomla` and `… wordpress` into `dist/`. The release notes say when a connector has a new version.

- **Joomla:** install the archive; after the first installation, *Set up ThreadCare* leads to the plugin. Set *Status* to *Enabled* and *Pairing* to *Yes*, save, copy the pairing string. *ThreadCare may* stays on *Report only* until you want it to update this site. Switch Joomla's automatic core updates off.
- **WordPress:** upload and activate the plugin, follow *Set up ThreadCare* (or *Settings > ThreadCare*), switch pairing on, copy the pairing string. *ThreadCare may* stays on *Report only* until you want it to update this site.

On Joomla these settings are a Super User's: log in as one. On WordPress they need the right to manage options.

In ThreadCare: *Add a site*, give it a name, paste the pairing string. Details: [docs/CONNECTOR.md](docs/CONNECTOR.md).

## 4. Updates by hand

ThreadCare reads only, until you allow more in two places:

1. **On the site,** in the connector: *ThreadCare may* - *Report only* (the default), *small updates* (patch and minor) or *every update*. The connector itself refuses what goes beyond it.
2. **In ThreadCare,** on the page of the site, in the box *Updates*: choose the backup before an update. Either a profile of ThreadSafe, or *Update without a backup* for a site you can restore otherwise. You may set a text that the front page must show; it is checked before and after every update.

**Backups by ThreadSafe** need ThreadSafe 1.5.0 or newer and a profile for each site there. In ThreadSafe, *System > API*: make a client for ThreadCare with these profiles and the address of ThreadSafe as ThreadCare reaches it (HTTPS). In ThreadCare, *System > Backup*: paste the pairing string, once for all sites. The clocks of both hosts may differ by two minutes at most. A new profile: in ThreadSafe, *System > API*, *Change profiles* beside the client (ThreadSafe 1.7.0 or newer; the pairing stays), then in ThreadCare *Read profiles again*. With an older ThreadSafe a client cannot be changed: add the profile to a new client and pair again.

Then *Read now*, choose in the box *Update* on the page of the site, confirm, and follow the run. For several sites at once use the menu entry *Updates*: tick across sites, review, and start one run for each; the cron address carries them on, so it must be called. Set up mail (section 6) before: it is how you learn of a failed update of a run you do not watch. Details: [docs/WEB.md](docs/WEB.md).

Good to know:

- A step of a run can take a while. The host should allow PHP to run for some minutes, or at least not end a script at 30 seconds; a step that is cut off is asked about again. An update is given up only when the site has given no answer for ten minutes (a WordPress site in maintenance mode says 503 meanwhile), at the latest an hour after it began.
- Sites updated together are backed up one after the other, as ThreadSafe makes one backup at a time. A backup may wait six hours for its turn and has one hour once it is being made; both count from there, not from the start of the run.
- Switch off other programs that update the same site by themselves (Joomla's automated core update, WordPress auto-updates, plugins such as Easy Updates Manager).

## 5. Updates by themselves

Optional, and off until you turn it on for a site. Before you do:

- **Switch off every other automatic update on that site:** the automated core update of Joomla, the auto-updates of WordPress, plugins such as Easy Updates Manager or HTProtect. Two programs updating the same site is how an update goes wrong unseen.
- Have the backup choice of the site set to a profile of ThreadSafe: without a backup source nothing is updated by itself.
- Call the cron address (section 2) at least as often as a window lasts (hourly is plenty for the default window of three hours), and set the time zone on *System > Automatic*; it is UTC until you do.
- Set up mail (section 6): a failed update blocks the site and is mailed at once, and the summary tells what was installed.

Then, on the page of the site, the tile *Updates*: turn on *Automatic updates*, choose minor updates or patches only and the waiting time (3 days by default, counted from the first time ThreadCare saw the version offered), and look at the window. The page of the updates says for each pending update what will happen and when. Major updates always wait, unless you set that one component to *automatic*. Details: [docs/WEB.md](docs/WEB.md).

**Somebody at work.** *Presence* says on demand whether an editor or administrator is at work on your sites, and automatic updates wait while one is. Both need the Joomla connector 0.5.0 or the WordPress connector 0.7.0, or newer; a site with an older one is *unknown* and is not waited for. Before work on your server, `bin/threadcare presence` ends with 0 only when every site is free (docs/WEB.md).

## 6. Mail

On the page *System*, part *Mail*: recipient, sender, daily or weekly, and `mail()` or SMTP. Send the test mail.

## 7. A new version of ThreadCare

The overview and *System > Update* say when a newer release exists; an installation asks GitHub once a day, from its cron calls, or at once with *Check for a newer version* on that page. Nothing is installed by itself. Read the notes of the release first. Then either press *Get X.Y.Z* on *System > Update* (password and code; the download is used only if its signature fits) and go on with step 4, or do it by hand:

1. Download `threadcare-X.Y.Z.zip` and `threadcare-X.Y.Z.zip.sig` from the page of the release. 
2. *System > Update*: upload the package and its signature `threadcare-X.Y.Z.zip.sig` (or put both into `<home>/updates/` by FTP if the package is larger than the host's upload limit), enter your password and a code of the second factor. This is asked again on purpose: a stolen login alone cannot put code on the host.
3. The package is checked against its signature and against its own list of files, and unpacked in steps. Nothing is running from it yet; the page says when it is ready.
4. *Switch to X.Y.Z* replaces the running version. ThreadCare copies its small state files, switches, and asks its own address, with a one-time token, whether the new version answers. If it does not, the old version and the data are put back by themselves, and the page says so. A host that cannot reach its own address needs the box *Do not start the new version to check it*; then you look at the page yourself.
5. The previous release stays on the host. Older ones are removed: two are kept.

**A release without a signature, or a lost key.** The signature protects the way through the web pages, where a login would otherwise be enough. Who can write files on the host, or has a shell, is not held back by it:

- With a shell: `bin/threadcare self-update` takes the SHA-256 from `SHA256SUMS`, without a signature (below).
- With FTP, after the maintainer made a new key: replace `<home>/releases/<version>/src/Release/release-key.pem` of the running release by the new public key. Releases signed with the new key are accepted from then on. Do the same at once if a private key was stolen.

The switch waits while the cron address is at work and while an update of a site is going on; try again in a minute. Your data is not part of a release and is not replaced. A package that is older than what runs, whose data format is older than your data, or whose path leaves the release is refused; going back to an older package needs the box that says so.

The same on the command line, as the user of the web server:

```bash
php <home>/bin/threadcare self-update threadcare-X.Y.Z.zip --sha256=<sum>
```

(`--no-check` is the box above, `--downgrade` the confirmation of an older package.)

### Going back

*System > Update* offers *Go back to <previous version>*, with the password and a code again, or `php <home>/bin/threadcare self-update --rollback`. It does the same as the switch, towards the previous release, and keeps the data of today. If a new version makes trouble that its page cannot show, change the file `<home>/current.php` by hand: after its first line it holds `{"release":"X.Y.Z"}`; put the name of the previous release there, it lies next to it in `releases/`. Copies of the state files from before the last two switches are in `<home>/data/update-backup/`; older ones are removed, as each holds the secrets of the sites. The known vulnerabilities are not in them: they are read again from their sources.

### What is not yet known

ThreadCare is tried on Apache with PHP's own limits of 5 seconds and 64 MB, on the built-in server, and on one shared host with `open_basedir` (installation, update, cron). Not yet on every host: if the installer or an update does not work on yours, `doctor` and the page of the installer say what stopped; please tell what the host is.

## Keeping it

- **Back up `data/`** (in the home), and keep the copy private: it holds the secrets of the connectors and the SMTP password.
- **Connectors:** they are updated like other extensions (section 3); a new archive installed over the old one works too. Pairing stays. A connector older than 0.2.0 (Joomla) or 0.3.0 (WordPress) can be read but not updated through.
- **Locked out:** `php <home>/bin/threadcare admin password`, `php <home>/bin/threadcare admin two-factor off`. Without a shell: delete `data/two-factor.json` to set up the second factor again, or `data/account.json` to start over with the setup page (the sites stay).
