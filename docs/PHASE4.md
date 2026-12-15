# Stage 4: installing and updating ThreadCare itself

Status: **planned (2026-12-15), decisions of section 7.1 settled.**

ThreadCare updates other programs and cannot yet update itself. Today it is a folder with `composer install --no-dev` that is uploaded and, for a new version, replaced by hand ([INSTALL.md](../INSTALL.md), "Keeping it"). A half-replaced folder, a forgotten `composer install` or a lost `data/` break an installation that is supposed to look after other people's sites. This stage gives ThreadCare what ThreadSafe has had since its phase 7 ([`../threadsafe/docs/PHASE7.md`](../../threadsafe/docs/PHASE7.md)): a release package, a layout that makes a switch of versions one atomic step, a web installer, and an update from the web interface that checks, switches and rolls back. The design is copied from there and adapted (CONCEPT 12.2, point 1: copy first, make a library when both have settled). Further backup sources, which stood here before, move to "later" in [CONCEPT.md](CONCEPT.md) section 10.

## 1. Done when

A release package built by a tool is installed on a clean Docker host with PHP's limits turned down (5 seconds, 64 MB) by the web installer and works: setup, login, the cron address. A newer release is uploaded under *System > Update* with its SHA-256 and replaces the running one; the sites, rules, runs, mail settings and secrets are there afterwards. A new version that does not start is rolled back by itself and the old one answers again. The update is refused while an update run of a site is going. The two newest releases stay on the host.

## 2. Design

### 2.1 Versions and the release

- `Version::CURRENT` is stamped at the build; the tag `vX.Y.Z` must equal it. Releases below 1.0.0 are marked pre-release on GitHub.
- `php tools/build-release.php --version=X.Y.Z` makes `threadcare-X.Y.Z.zip` (program files, the autoloader of `composer install --no-dev`, `public/`, the built connectors from `dist/`, `release.json`) and `threadcare-install.php` (2.3). `release.json` holds the version, the data format (2.5) and the SHA-256 of every file. Builds are reproducible: the same sources give the same bytes.
- Next to them `SHA256SUMS`. Nothing is signed in this stage; the sum comes from the release page of the repository, which the person trusts as they trust the download.
- A package stays small (the program is about 1 MB with the connectors) so that it passes the usual upload limits (2 MB `upload_max_filesize`).

### 2.2 The layout on a host

```
<home>/                 the home of the installation, outside the document root if the host allows
  current.php           the pointer: <?php return ['release' => '0.1.0', 'path' => '.../releases/0.1.0'];
  releases/0.1.0/       one release, all of it
  releases/0.1.1/
  data/                 as today; THREADCARE_DATA may still point elsewhere
  updates/              uploaded packages, until verified
<document root>/        public/: index.php is a stub that reads the pointer as text (not by include, so that opcache cannot hold an old one) and runs the public/index.php of that release
```

- The static files of a release (`app.css`, `app.js`, the favicon) are served through the stub with `?v=` as now, so that the document root never holds files of a version.
- A **clone** of the repository has no pointer and keeps working as now; its update is `git pull` and `composer install`, and the update page says so.
- The home may be inside the document root if the host gives no other place; then the shipped `.htaccess` files keep everything but the stub closed, as today.

### 2.3 The web installer

`threadcare-install.php` is one file that is also a ZIP archive with the release inside. Uploaded to the document root and opened, it asks for a key from a file next to it (`threadcare-install-key.php`, read by FTP), then walks through: the preflight (2.4), where the home goes, the check that it can write there, unpacking, making the layout and the stub, and the first start, where the existing setup page (key in `data/setup-key.php`, password, second factor) takes over. At the end it removes itself and its key file, and says if it could not.

### 2.4 The preflight, shared

One list of checks, used by the installer, the update and `bin/threadcare doctor`: PHP 8.4 or newer, `json`, `mbstring`, `openssl`; the home and `data/` writable; `allow_url_fopen` or the stream wrapper ThreadCare needs for HTTPS; `max_execution_time` and the memory for the update steps; the rewrite of the cron address; free space for a second release. Each check says what it found and what to do.

### 2.5 The update from the web interface

*System > Update* shows the version, the layout (release or clone) and the preflight. It **never contacts GitHub** (decided, 7.1): the person gives a `threadcare-X.Y.Z.zip` and the SHA-256 from the release page, by upload or by putting the file in `<home>/updates/`. Then, in steps that each stay below the web limits:

1. **Verify:** the SHA-256 of the file equals the one typed. `release.json` is read; the version must be newer (a downgrade asks for a confirmation); its data format must not be older than the data on the host. Nothing of the package runs before this.
2. **Unpack** into `releases/X.Y.Z/`, refusing any path that leaves it (`..`, absolute paths, links); check every file against the hashes of `release.json`.
3. **Preflight** with the requirements of the new version, which it brings itself.
4. **Switch,** under the lock the cron address takes and only when no run of a site is going (`RunStore`, state *running*): copy the small state files to `data/update-backup/<from>-<time>/`, run the migrations (2.6), rewrite `current.php` atomically.
5. **Health check:** the running version calls its own address with a one-time token and expects the new version to answer. A box *Do not start the new version to check it* lets a host that cannot reach its own address go on. On failure the pointer is put back and the data restored.
6. The previous release stays for a manual rollback; older ones are removed (two are kept). The result goes to the page and to `data/update-log.json`.

The command line has the same steps: `php bin/threadcare self-update <package> --sha256=<sum>` (the word `update` is the one for sites). Nothing updates by itself, not even a hint that a version exists: finding one is the person's.

### 2.6 The data format and the migrations

`data/version.json` holds `{"dataFormat": N, "program": "X.Y.Z"}`. A program that finds data of a newer format refuses to start and says so, so that an old release put back by hand cannot damage newer data. A list of migrations, empty at first, runs once at the first start of a new release. The format number is raised only by a release that changes what is stored.

### 2.7 The release process

`.github/workflows/release.yml` on a tag `vX.Y.Z`: builds with PHP 8.4, runs `composer check`, installs the result on a clean PHP 8.4 (`tools/test-release.php`), and attaches `threadcare-X.Y.Z.zip`, `threadcare-install.php` and `SHA256SUMS`. The push of the tag is the owner's, as every push.

### 2.8 What this stage does not do

No fetching from GitHub, no hint that a new version exists, no automatic update. No signed packages. The connectors on managed sites are not touched: they are installed and replaced by hand there, and the Update page only tells which version of them this release carries. No Windows host, no host without write access to its own files (the update says why it cannot run).

## 3. Test strategy

- **Unit tests:** the checksum and the refusal of a wrong one; version order and downgrade; paths that leave the release; the atomic rewrite of the pointer and the stub's reading of it; the migrations and the refusal of newer data; the preflight with each check failing; the lock against a going run.
- **Docker, a fresh host** (`fresh`, as in ThreadSafe): a PHP with 5 seconds and 64 MB, Apache, nothing installed. The installer installs 0.1.0; the update moves it to 0.1.1; a deliberately broken 0.1.2 is rolled back; a package with a wrong sum, a package with a path out of the release and a downgrade are refused; the cron address works in every state.
- **The field test:** the owner installs and updates on a real host (work package 10).

## 4. Work packages

1. **Spikes:** what the stub and the layout need on common hosts (a home outside the document root, `.htaccess`, opcache after a pointer change, upload limits, a single file that is also a ZIP), read against ThreadSafe's findings ([`PHASE7.md`](../../threadsafe/docs/PHASE7.md) section 8 and the field test). The plan text is corrected where a spike says so.
2. **The release build:** `tools/build-release.php`, `release.json`, reproducibility, `tools/test-release.php`.
3. **The layout:** `Home` (the pointer), the stub, static files through it, the clone fallback, `data/version.json`.
4. **The shared preflight and `doctor`.**
5. **The web installer** and the single file.
6. **The update:** the section on *System*, `self-update`, the steps of 2.5, the migrations, the rollback.
7. **The release workflow,** `CHANGELOG.md`, the first release candidate.
8. **The `fresh` stack and the integration tests** of section 3.
9. **Documentation:** INSTALL.md (installation from the release, update, rollback), WEB.md, the stack README.
10. **The field test** by the owner on a real host.

## 5. Acceptance criteria

1. A release is built reproducibly, and the file the workflow attaches is the one the tests installed.
2. The installer installs on the fresh host with 5 seconds and 64 MB, and the installation passes setup and the cron address.
3. An update with a right package replaces the version, keeps all data, and leaves the previous release.
4. A wrong sum, a path that leaves the release, a downgrade without confirmation and newer data are refused, and nothing is changed.
5. A new version that does not answer is rolled back by itself; the old one answers again.
6. The update is refused while a run of a site is going, and a cron call during the switch waits or leaves.
7. `composer check` and the integration tests are green; INSTALL.md describes what was tried.

## 6. Risks

| Risk | What holds |
|---|---|
| An update breaks the installation that updates other sites | Preflight before, health check after, automatic rollback, the previous release kept |
| A switch while a run is going leaves a site half updated | No switch while any run is running; the cron address does not start one during it |
| A forged or damaged package | The sum from the release page, every file against `release.json`, no code of the package runs before this |
| Opcache holds the old release | The stub reads the pointer as text and the new release is a new path |
| A host without a home outside the document root | The home inside it, closed by `.htaccess`; the installer checks that `data/` cannot be fetched |
| The data of an installation is lost by an update | `data/` is outside every release; the small state files are copied before the switch; the format is checked |

## 7. Decisions

### 7.1 Settled (2026-12-15, with the owner)

- ThreadCare **never fetches** a release by itself: the person supplies the package and its SHA-256, as with ThreadSafe.
- The stage includes the **web installer**, not only the update.
- Taken from ThreadSafe unless a spike says otherwise (to be confirmed with the owner when the first release is near): the layout of 2.2, two releases kept, the first release 0.1.0 as pre-release, the code copied from there and adapted.

### 7.2 Open, with a recommendation

| # | Question | Recommendation |
|---|---|---|
| 1 | Where does the home go by default | `<document root>/../threadcare-home` if writable, else inside the document root, closed |
| 2 | Are the connector packages part of a release | Yes: one version number to look at, and the page tells which connector version they carry |
| 3 | Name of the command | `self-update`, because `update` is for sites |
