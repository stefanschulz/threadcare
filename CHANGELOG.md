# Changelog

## Unreleased

## [1.10.3]

The Joomla connector is new (0.6.1), so that a site's update list shows its name and a description.

### Changes

- Joomla connector 0.6.1: the same code under a new version, for the website to write its update file anew.

## [1.10.2]

One line less where a Joomla site listed an extension twice. The connectors are unchanged.

### Changes

- The release tells the website the connectors' names and descriptions in plain words, for the update lists of the sites.

### Fixes

- *Installed* shows two extensions of one name and version as one line.

## [1.10.1]

A fix for the grouped list of a Joomla site. The connectors are unchanged.

### Fixes

- With a Joomla connector before 0.6.0, *Installed* showed a package beside its component, as a second line of the same name. It is now found by its name.

## [1.10.0]

On Joomla sites, a product of several extensions is one line in *Installed*. The Joomla connector is new (0.6.0).

### Changes

- On a Joomla site, *Installed* shows a package, or a component with its modules and plugins, as one line with its parts behind it. A part with an update is always shown. *n active* counts these lines.
- The Joomla connector (0.6.0) says which package an extension came with. Without it the parts are grouped by name.

## [1.9.1]

*Presence* is a table now, and you choose which sites are asked. The connectors are unchanged.

### Changes

- *Presence* is a table like the *Schedule*: state, how many are at work and when last seen, side by side. The sites to ask can be ticked, or limited to Joomla or WordPress.

## [1.9.0]

ThreadCare says whether somebody is at work on a site, and automatic updates wait while somebody is. Both connectors are new (WordPress 0.7.0, Joomla 0.5.0).

### Changes

- *Presence*: who is at work on the sites, asked on demand, for all sites or for one; the confirmation before an update says it too.
- Automatic updates wait while somebody is at work on a site. After three windows held back, one mail says so.
- `bin/threadcare presence` asks the same, and says by its exit code whether all are free. The connectors WordPress 0.7.0 and Joomla 0.5.0 answer it: editors and administrators seen within 15 minutes, a count without names. A site with an older connector is *unknown*.

### Fixes

- Joomla: an extension that names itself by a key of its language file (*PLG_SYSTEM_…*) is listed by its English name. Connector 0.5.0.

## [1.8.2]

A Joomla product of several extensions is no longer listed as vulnerable for its modules and plugins, and *Security* names one thing only. The connectors are unchanged.

### Changes

- The menu entry *Security* is now *Vulnerabilities*, and *System > Security*, with the passkeys, is now *System > Sign-in*. The two had one name and nothing to do with each other.

### Fixes

- Joomla: the modules and plugins of a product are no longer listed as vulnerable because they carry a version number of their own, such as *1.0*, beside a component that is not affected. Since 1.8.1 such a *1.0* counts as *1.0.0*, which made them show up. The wrong findings move to *No longer there* once the site is read again.

## [1.8.1]

Fixes from a review of the whole program. Among them: a Joomla 5 site with a pending update can be read again, and a session that ended stays ended. The connectors are new (Joomla 0.4.3, WordPress 0.6.2): update them on your sites.

### Fixes

- *System > Vulnerabilities* shows the notice the NVD asks for only where the NVD is chosen.
- Sites updated together: a run is no longer given up as *The backup took too long* because it began long ago while its backup waited behind those of other sites. The time counts from the request for the backup: it may wait for its turn in ThreadSafe for six hours and has one hour once it is being made. The cron address gives all open runs a step in turn instead of staying with the first that waits.
- A slow update is no longer reported as failed within seconds: if the server cuts the request off while the site goes on, and the site answers 503 meanwhile, ThreadCare asks again until the site has been silent for ten minutes, at the latest an hour after the update began. A failure for silence says if the site shows the new version after all.
- An update is no longer reported as left out (*This site knows no such job*), and left without the check of the site, when the request was cut off while the connector still searched for updates. The connectors note the job before they search (Joomla 0.4.2, WordPress 0.6.2); for older ones ThreadCare asks again and then settles the job by what the site shows, checking it as after every update.
- A Joomla 5 site could not be read (*The site answered with an error (500)*) as soon as an extension offered an update: the connector handed Joomla's check for a download key the wrong kind of object (broken since 0.4.1, fixed in Joomla connector 0.4.3). ThreadCare cannot bring the new connector to a site it cannot read: update it in Joomla itself.
- *Update now* starts only what the confirmation showed. Before, a site that had been read again meanwhile could be updated to another version than the confirmed one, a major version among them; now nothing is started for it, and the page names the component with both versions.
- A session that ended stays ended. A request that was still running when you logged out, or when the password or the second factor was changed, wrote its session back at its end, and the old cookie was good again.
- Removing a site removes the history of its updates too, and is refused while one of them runs. Before, the history stayed: a new site of the same name took it over, with a run it showed as running, and a running run of a removed site kept ThreadCare from updating itself, with no page to stop it on. Such left-overs hold nothing up any more, and are thrown away when a site of that name is added.
- Known vulnerabilities: a version is no longer taken for another because of a zero at its end (*2.9.0* and *2.9* are one version). Vulnerabilities could be missed, or shown for a version that no longer has them.
- A site that sends its answer drop by drop no longer holds ThreadCare for hours. The time limit of a call counts until the answer is complete, not only while nothing arrives; the cron address, with all other sites and the mails, waited as long as such an answer went on.
- Ticking off a failed update is no longer undone by the failure mail: sending can take many seconds, and the mail then saved the run as it was before.
- Two starts of the same site at the same moment, by a double click or by hand while the rules start, no longer make two runs.
- A vulnerability of WordPress itself is listed and mailed once, with the smallest update that ends it. It stood twice, one of them saying that no update is offered.
- Choosing no source of vulnerabilities no longer moves the open findings to *No longer there*. They stay and count, and say on what day the sources were last read.
- The text set for a site is found where the page writes it with HTML entities, such as `M&uuml;ller &amp; S&ouml;hne` for *Müller & Söhne*. Such a site was refused before every update.
- What did not work is no longer shown like success: a site that could not be read, a start that started nothing and *Not saved* are errors and stay on the page; what was done only in part is a warning.
- The activity no longer misses changes made from the command line: a site added that does not answer yet, a backup connection added or removed, and an update of ThreadCare that failed. A site added there is now found by *only this*.
- The summary mail keeps its time of day. It came a cron call later each time a call was a few seconds early, over a month by hours.
- Cancelling a step back to the release that is kept no longer deletes it, and with it *Go back to …*.
- Of the copies of the data taken before ThreadCare updates itself, the two newest are kept, without the known vulnerabilities. They piled up, each with the secrets of the sites.
- Pages no longer grow slower with the history: the runs of a site are read once for a page, and only the newest 100 of a site are kept, besides those still going, failed and not ticked off, or with a mail that has not gone.
- A backup source that is silent for a moment no longer ends a run: it is given up after ten minutes of silence, not after three calls that may be seconds apart.

## [1.8.0]

The American vulnerability database can be asked too, beside or instead of the European one.

### Changes

- The American *National Vulnerability Database* (NIST) can be asked for known vulnerabilities too: *System > Vulnerabilities* chooses the European one, the American one or both. The European one stays the choice until it is changed. A vulnerability both know is listed once.

## [1.7.1]

It can be seen where the sources of known vulnerabilities stand.

### Changes

- The page *Security* says for each source when it was last read, or how far a first or monthly read is.
- The activity notes when a source was read through, and when one has not answered for a day.

## [1.7.0]

ThreadCare knows about known vulnerabilities: it shows what concerns the sites, mails it, and can let the update that ends one go without waiting.

### Changes

- The cron address fetches the known vulnerabilities of Joomla and WordPress from the European Vulnerability Database (ENISA). Nothing about the sites is sent.
- Known vulnerabilities of what is installed are shown: on the tiles, the newest below them, and on the new page *Security*, also where no update is offered. A finding can be set aside for a site with *Does not apply*.
- A mail tells at once of a vulnerability that concerns a site, and again when an update that ends it is offered. The summary mail names how many are open for each site.
- A site can let updates that end a known vulnerability go without waiting: *Updates that end a known vulnerability do not wait*, off until turned on. Which kinds run by themselves stays as it is.
- A confirmation such as *Read 7 sites* can be closed, and fades by itself after a while. Warnings and errors stay.

## [1.6.2]

A calmer web interface: nothing jumps while an update runs.

### Fixes

- Text no longer jumps for a moment when a page is loaded again, as a running update does it: the fonts are kept by the browser and asked for early.
- *Remove* on the page of a site, and other boxes with a tick before their button, have room between their parts.
- The page of a running update no longer shows *Continue* now and then, which moved the *Stop* button. The button is only there without scripts.

### Changes

- The page of an update run names the backup above the updates, in the order things happen.

## [1.6.1]

The hint that a connector is out of date goes away with its update.

### Fixes

- After a connector was updated through ThreadCare, the hint that it is out of date could stay until the next reading of the site.

## [1.6.0]

Running updates can be stopped, one run or all of them.

### Changes

- A running update can be stopped, and on *Updates* all of them at once. What is being updated is finished; nothing further is started.

## [1.5.1]

An update that brings a newer version than the offered one is no longer reported as failed.

### Fixes

- An update that brought a newer version than the offered one was reported as failed, and blocked the site. It counts as done now, and the messages say which version arrived (connectors: WordPress 0.6.1, Joomla 0.4.1).

## [1.5.0]

An update whose package cannot be had, mostly for want of a licence or download key, is marked and counted apart, and no rule takes it.

### Changes

- The boxes under *System > Update* take the whole width of the page.
- An update whose package cannot be had is marked and counted apart, and no rule takes it; by hand it can be chosen, with a warning. This needs the new connectors (WordPress 0.6.0, Joomla 0.4.0). A failed download on Joomla is named as such in every language of the site.

## [1.4.1]

Download keys no longer travel in the messages of a site, and a newer version can be asked for at once.

### Changes

- *System > Update* has a button that asks GitHub for a newer version at once, and says when it was last asked.
- Addresses in the messages of a site are cut down to their host, as a download key or licence can be part of them. Joomla connector 0.3.1 and WordPress connector 0.5.1 do it on the site; ThreadCare does it too with what older connectors send. What a history already holds stays as it is.

## [1.4.0]

The WordPress connector shows its details and installs an update of itself only if the checksum fits.

### Changes

- The signing tools no longer show the passphrase while it is typed on Windows, and making a key asks for it twice.
- WordPress connector 0.5.0 answers "View details" on the plugin page, and installs an update of itself only if the download matches the published SHA-256.

## [1.3.1]

A release is signed only after it was compared with the sources.

### Changes

- `tools/sign-release.php` builds the package from the tag and signs only if the one on GitHub is the same, byte for byte.
- A release stays a draft until it is signed, so that no installation is told of a version that its web pages would refuse.
- The fetched package is used by the sum of the very bytes whose signature was checked.

## [1.3.0]

ThreadCare says when a newer version of it exists, and can fetch it itself.

### Changes

- The overview and *System > Update* say when a newer release exists. An installation asks GitHub once a day, from its cron calls; nothing about it or its sites is sent.
- *System > Update* gets a button that downloads that release. It is used only if its signature fits the key that came with ThreadCare; switching to it stays a step of its own.
- A package uploaded by hand needs its signature (`threadcare-X.Y.Z.zip.sig`) too, instead of the SHA-256. The command line still takes the SHA-256.

## [1.2.0]

The connectors are ready to be updated like other extensions, and show the pairing string with a button that copies it.

### Changes

- Joomla connector 0.3.0 and WordPress connector 0.4.0 look for updates of themselves at www.the-loom.de. Until that address serves them, they find none. They have to be installed once more by hand on every site.
- Joomla connector 0.3.0 and WordPress connector 0.4.0 show the pairing string as code, with a button that copies it.

## [1.1.0]

- The tiles of the overview say when the next automatic update of a site is due, or why none is coming.
- A site whose connector is older than the one that comes with ThreadCare says so on its tile.

## [1.0.1]

- An update without a package (a paid plugin whose licence has run out, say) no longer stops the run: it is skipped, the others are installed, and the rules leave that version alone. WordPress connector 0.3.2: install it anew on WordPress sites, above all on those that are not in English.

## [1.0.0]

The first release: the update management of remote Joomla and WordPress sites. Needs PHP 8.4. It follows the release candidates 0.1.0-rc.1 to 0.1.0-rc.11; an installation of one of them is updated under *System > Update*.

- One overview of the updates of remote Joomla and WordPress sites, read by cron, with mails about what is due; *Read all* reads every site at once.
- Updates by hand or by rule (*Automatic updates*, also per component), with a backup through ThreadSafe before them and a check of the site after them. Joomla's core is not updated on a site paired over `http`.
- A schedule of the update windows of all sites, and all pending updates on one page.
- *Activity*: what ThreadCare did and what became of it, in one list under *System > Activity*, and the last five entries on the overview: updates and their backups, sites added or changed, settings, logins and passkeys, the update of ThreadCare itself, and what the command line changes. Refused logins are listed up to 20 an hour.
- Log in with a passkey, added under *System > Security*, besides password and second factor. If someone else may have been in, also run `bin/threadcare admin passkey remove-all`.
- Installation with `threadcare-install.php`: upload one file and open it. Updates of ThreadCare itself under *System > Update* or with `threadcare self-update`, with the way back to the previous release.
- Light and dark scheme, a menu with icons that folds, a logo of its own.
- The connectors for the sites are in the package and files of their own on the page of the release: Joomla 0.2.3, WordPress 0.3.1. Paired sites need no update for them.

Check a download against `SHA256SUMS`.
