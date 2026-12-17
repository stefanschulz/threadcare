# Installing ThreadCare

ThreadCare shows the pending updates of your Joomla and WordPress sites, mails a summary, and installs updates by hand on the sites that allow it (docs/WEB.md), with a backup by ThreadSafe before them if you have one.

## What you need

- A web host with PHP 8.4 or newer and the extensions `json`, `mbstring` and `openssl`, reachable by HTTPS. Outgoing connections to your sites must be allowed; to www.php.net too, if you want the hints about newer PHP versions.
- Something that calls one address every few minutes: a cron job of the host or a cron service.
- To prepare the files: PHP and Composer on your own computer, if the host has no shell.
- Sites with Joomla 5 or 6 on PHP 8.1 or newer, or WordPress 6.0 or newer on PHP 7.4 or newer.

## 1. ThreadCare

1. Get the program and install what it needs (nothing but the autoloader):

   ```bash
   composer install --no-dev
   ```

2. Upload the folder to the host. Point the document root of a (sub)domain at `public/`. If the host does not allow that, the shipped `.htaccess` files (Apache) keep everything but `public/` closed; check that `<address>/data/account.json` cannot be fetched.
3. Make sure the web server can write to `data/`. To keep it elsewhere, set the environment variable `THREADCARE_DATA`.
4. Open the address. The first visit asks for the key in `data/setup-key.php` (read it by FTP or with the file manager of the host) and for a password of at least 10 characters.
5. Log in and set up the second factor with an authenticator app. **Keep the recovery codes.**

With a shell, the password can be set there instead, as the same user as the web server: `php bin/threadcare admin password`.

## 2. Regular reading

The page *System*, part *Cron*, shows the address `…/cron/<secret>`. Let a cron job or a cron service call it every 5 to 15 minutes, for example:

```bash
*/10 * * * * curl -fsS https://care.example.org/cron/<secret> >/dev/null
```

If the server does not rewrite addresses, use `…/index.php?cron=<secret>`. Keep the address secret.

## 3. Connectors on the sites

Build the two archives once, on your computer:

```bash
php tools/build-connector.php joomla
php tools/build-connector.php wordpress
```

They lie in `dist/`.

- **Joomla:** install the archive, enable the plugin *System - ThreadCare*, open it and set *Pairing* to *Yes*, save, copy the pairing string. *ThreadCare may* stays on *Report only* until you want it to update this site. Switch Joomla's automatic core updates off.
- **WordPress:** upload and activate the plugin, open *Settings > ThreadCare*, switch pairing on, copy the pairing string. *ThreadCare may* stays on *Report only* until you want it to update this site.

On Joomla these settings are a Super User's: log in as one. On WordPress they need the right to manage options.

In ThreadCare: *Add a site*, give it a name, paste the pairing string. Details: [docs/CONNECTOR.md](docs/CONNECTOR.md).

## 4. Updates by hand

ThreadCare reads only, until you allow more in two places:

1. **On the site,** in the connector: *ThreadCare may* - *Report only* (the default), *small updates* (patch and minor) or *every update*. The connector itself refuses what goes beyond it.
2. **In ThreadCare,** on the page of the site, in the box *Updates*: choose the backup before an update. Either a profile of ThreadSafe, or *Update without a backup* for a site you can restore otherwise. You may set a text that the front page must show; it is checked before and after every update.

**Backups by ThreadSafe** need ThreadSafe 1.5.0 or newer and a profile for each site there. In ThreadSafe, *System > API*: make a client for ThreadCare with these profiles and the address of ThreadSafe as ThreadCare reaches it (HTTPS). In ThreadCare, *System > Backup*: paste the pairing string, once for all sites. The clocks of both hosts may differ by two minutes at most. A new profile: add it to a new client and pair again (a client cannot be changed).

Then *Read now*, choose in the box *Update* on the page of the site, confirm, and follow the run. For several sites at once use the menu entry *Updates*: tick across sites, review, and start one run for each; the cron address carries them on, so it must be called. Set up mail (section 6) before: it is how you learn of a failed update of a run you do not watch. Details: [docs/WEB.md](docs/WEB.md).

Good to know:

- A step of a run can take a while. The host should allow PHP to run for some minutes, or at least not end a script at 30 seconds; a step that is cut off is asked about again.
- Switch off other programs that update the same site by themselves (Joomla's automated core update, WordPress auto-updates, plugins such as Easy Updates Manager).

## 5. Updates by themselves

Optional, and off until you turn it on for a site. Before you do:

- **Switch off every other automatic update on that site:** the automated core update of Joomla, the auto-updates of WordPress, plugins such as Easy Updates Manager or HTProtect. Two programs updating the same site is how an update goes wrong unseen.
- Have the backup choice of the site set to a profile of ThreadSafe: without a backup source nothing is updated by itself.
- Call the cron address (section 2) at least as often as a window lasts (hourly is plenty for the default window of three hours), and set the time zone on *System > Automatic*; it is UTC until you do.
- Set up mail (section 6): a failed update blocks the site and is mailed at once, and the summary tells what was installed.

Then, on the page of the site, the tile *Updates*: turn on *By itself*, choose minor updates or patches only and the waiting time (3 days by default, counted from the first time ThreadCare saw the version offered), and look at the window. The page of the updates says for each pending update what will happen and when. Major updates always wait, unless you set that one component to *automatic*. Details: [docs/WEB.md](docs/WEB.md).

## 6. Mail

On the page *System*, part *Mail*: recipient, sender, daily or weekly, and `mail()` or SMTP. Send the test mail.

## Keeping it

- **Back up `data/`**, and keep the copy private: it holds the secrets of the connectors and the SMTP password.
- **New version:** replace the program files, keep `data/`, run `composer install --no-dev` again. Build the connectors anew and install them over the old ones; pairing stays. A connector older than 0.2.0 (Joomla) or 0.3.0 (WordPress) can be read but not updated through.
- **Locked out:** `php bin/threadcare admin password`, `php bin/threadcare admin two-factor off`. Without a shell: delete `data/two-factor.json` to set up the second factor again, or `data/account.json` to start over with the setup page (the sites stay).
