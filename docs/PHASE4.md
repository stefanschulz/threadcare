# Stage 4: installing and updating ThreadCare itself

Status: **built (planned 2026-12-15); all 10 work packages done, the field test on a real host included (section 9).**

ThreadCare updates other programs and cannot yet update itself. Today it is a folder with `composer install --no-dev` that is uploaded and, for a new version, replaced by hand ([INSTALL.md](../INSTALL.md), "Keeping it"). A half-replaced folder, a forgotten `composer install` or a lost `data/` break an installation that is supposed to look after other people's sites. This stage gives ThreadCare what ThreadSafe has had since its phase 7 ([`../threadsafe/docs/PHASE7.md`](../../threadsafe/docs/PHASE7.md)): a release package, a layout that makes a switch of versions one atomic step, a web installer, and an update from the web interface that checks, switches and rolls back. The design is copied from there and adapted (CONCEPT 12.2, point 1: copy first, make a library when both have settled). Further backup sources, which stood here before, move to "later" in [CONCEPT.md](CONCEPT.md) section 10.

## 1. Done when

A release package built by a tool is installed on a clean Docker host with PHP's limits turned down (5 seconds, 64 MB) by the web installer and works: setup, login, the cron address. A newer release is uploaded under *System > Update* with its SHA-256 and replaces the running one; the sites, rules, runs, mail settings and secrets are there afterwards. A new version that does not start is rolled back by itself and the old one answers again. The update is refused while an update run of a site is going. The two newest releases stay on the host.

## 2. Design

### 2.1 Versions and the release

- `Version::CURRENT` is stamped at the build; the tag `vX.Y.Z` must equal it. Releases below 1.0.0 are marked pre-release on GitHub.
- `php tools/build-release.php --version=X.Y.Z` makes `threadcare-X.Y.Z.zip` (program files, the autoloader of `composer install --no-dev`, `public/`, the built connectors from `dist/`, `release.json`) and `threadcare-install.php` (2.3). `release.json` holds the version, the data format (2.5) and the SHA-256 of every file. Builds are reproducible: the same sources give the same bytes.
- Next to them the two connectors as files of their own (added after rc.2: inside the package nobody found them) and `SHA256SUMS`. Nothing is signed in this stage; the sum comes from the release page of the repository, which the person trusts as they trust the download.
- A package stays small (under 0.5 MB with the connectors, section 8) so that it passes the usual upload limits (2 MB `upload_max_filesize`).

### 2.2 The layout on a host

```
<home>/                 the home of the installation, outside the document root if the host allows
  current.php           the pointer: a first line that ends the script, then {"release":"0.1.0"} (section 8, point 4)
  bin/threadcare        the launcher: reads the pointer and starts bin/threadcare of that release; the crontab line names it
  releases/0.1.0/       one release, all of it
  releases/0.1.1/
  data/                 as today; THREADCARE_DATA may still point elsewhere
  updates/              uploaded packages, until verified
<document root>/        index.php, the stub: reads the pointer as text (not by include, so that opcache cannot hold an old one), serves the static files of that release and runs its public/index.php
```

- The static files of a release (`app.css`, `app.js`, the favicon) are served through the stub with `?v=` as now, so that the document root never holds files of a version.
- A **clone** of the repository has no pointer and keeps working as now; its update is `git pull` and `composer install`, and the update page says so.
- The home may be inside the document root if the host gives no other place; then the `.htaccess` files keep everything but the stub closed, and the installer uses such a home only if a test file in its `data/` cannot be fetched.

### 2.3 The web installer

`threadcare-install.php` is one file that is also a ZIP archive with the release inside. Uploaded into an empty directory that is a document root and opened, it makes a key file next to itself (`threadcare-install-key.php`, read by FTP or the file manager) and asks for the key, then walks through: the preflight (2.4), where the home goes, the check that it can write there, unpacking, making the layout and the stub, and the first start, where the existing setup page (key in `data/setup-key.php`, password, second factor) takes over. At the end it removes itself and its key file, and says if it could not.

### 2.4 The preflight, shared

One list of checks, used by the installer, the update and `bin/threadcare doctor`: PHP 8.4 or newer, `json`, `mbstring`, `openssl`, `zlib` (a ZIP is read with it, section 8); the home and `data/` writable; `allow_url_fopen` or the stream wrapper ThreadCare needs for HTTPS; `max_execution_time` and the memory for the update steps; the rewrite of the cron address; free space for a second release. Each check says what it found and what to do.

### 2.5 The update from the web interface

*System > Update* shows the version, the layout (release or clone) and the preflight. It **never contacts GitHub** (decided, 7.1): the person gives a `threadcare-X.Y.Z.zip` and the SHA-256 from the release page, by upload or by putting the file in `<home>/updates/`. Then, in steps that each stay below the web limits:

1. **Verify:** the SHA-256 of the file equals the one typed. `release.json` is read; the version must be newer (a downgrade asks for a confirmation); its data format must not be older than the data on the host. Nothing of the package runs before this.
2. **Unpack** into `releases/X.Y.Z/`, refusing any path that leaves it (`..`, absolute paths, links); check every file against the hashes of `release.json`.
3. **Preflight** with the requirements of the new version, which it brings itself.
4. **Switch,** under the lock the cron address takes and only when no run of a site is going (`RunStore`, state *running*; a site that was removed holds nothing up): copy the small state files to `data/update-backup/<from>-<time>/`, run the migrations (2.6), rewrite `current.php` atomically.
5. **Health check:** the running version calls its own address with a one-time token and expects the new version to answer. A box *Do not start the new version to check it* lets a host that cannot reach its own address go on. On failure the pointer is put back and the data restored.
6. The previous release stays for a manual rollback; older ones are removed (two are kept). The result goes to the page and to `data/update-log.json`.

The command line has the same steps: `php bin/threadcare self-update <package> --sha256=<sum>` (the word `update` is the one for sites). Nothing updates by itself, not even a hint that a version exists: finding one is the person's.

### 2.6 The data format and the migrations

`data/version.json` holds `{"dataFormat": N, "program": "X.Y.Z"}`. A program that finds data of a newer format refuses to start and says so, so that an old release put back by hand cannot damage newer data. A list of migrations, empty at first, runs once at the first start of a new release. The format number is raised only by a release that changes what is stored.

### 2.7 The release process

`.github/workflows/release.yml` on a tag `vX.Y.Z`: builds with PHP 8.4, runs `composer check`, installs the result on a clean PHP 8.4 (`tools/test-release.php`), and attaches `threadcare-X.Y.Z.zip`, `threadcare-install.php` and `SHA256SUMS`. The push of the tag is the owner's, as every push. The sources carry `X.Y.Z-dev`; a tag `vX.Y.Z` or `vX.Y.Z-rc.N` belongs to them if `X.Y.Z` is the same. The notes of the release are the section `## [<version>]` of CHANGELOG.md, and without it nothing is published. Since builds are reproducible, the test is given the files to attach (`--against`) and compares them with the ones it installs. The release is created as a draft; `tools/sign-release.php` publishes it (2.9).

### 2.8 What this stage does not do

No automatic update. (The hint, fetching from GitHub and signed packages were left out here and added later, 2.9.) The connectors on managed sites are not touched: they are installed and replaced by hand there, from `connectors/` of the package (INSTALL.md says so, and the release notes when one changes). The Update page does not show their versions yet. No Windows host, no host without write access to its own files (the update says why it cannot run).

### 2.9 A newer release: the hint, and fetching it (added after 1.2.0)

Uploading by hand meant downloading the package from GitHub only to upload it again.

- **The hint.** An installation asks `api.github.com` for the latest release (no drafts, no pre-releases) once a day, from a cron call, and shows a newer version on the overview and on *System > Update*. Only the tag is read. *Check for a newer version* there asks at once; it needs no password, because nothing is downloaded or changed but the hint.
- **Fetching.** *Get X.Y.Z* asks for password and second factor like an upload, downloads `threadcare-X.Y.Z.zip` and `.zip.sig` from addresses ThreadCare makes itself, over https only, and then goes the way of an uploaded package.
- **Uploading** asks for the signature as well, in place of the SHA-256: with the sum alone, whoever takes over the GitHub account could still hand the person a package with a fitting sum. A build without a public key keeps the sum.
- **The way out** is file access, which can change anything anyway: the command line takes the SHA-256 without a signature, and a lost key is replaced by writing the new public key over `release-key.pem` of the running release (INSTALL.md). The version inside must be the one asked for.
- **The signature** (ECDSA P-384) is what makes this safe enough: ThreadCare holds the secrets of every site, and a sum from the same page as the file proves nothing if that page is taken over. The private key is neither on GitHub nor on a web server; the public one is `src/Release/release-key.pem`. Without that file there is no button and no check. Nothing is installed without the person.
- **By the maintainer**, once: `php tools/signing-key.php <file outside the repository>`, and commit the public key. For each release, with Docker running: `php tools/sign-release.php <private key> X.Y.Z`. It builds the package again from the tag of the local clone, in the tools container, downloads the one of the draft with `gh`, and signs only if the two are byte for byte the same; then it attaches the signature and publishes the release. The passphrase is not shown while typed; on Windows PowerShell reads it, so the tool is run in PowerShell or cmd. Without this step the release stays a draft, and no installation hears of it.
- **What the comparison covers:** a package that was changed on GitHub, or by the workflow, gets no signature. It does not cover what is in the maintainer's own commits. A difference for a harmless reason, such as another version of Composer in the image and in the workflow, also means no signature; the build of 1.3.0 was identical.
- A lost or leaked key needs a new one; see the way out above. `tools/test-release.php` does the same with a key of its own, so the release is tested signed although the workflow has no private key.

## 3. Test strategy

- **Unit tests:** the checksum and the refusal of a wrong one; version order and downgrade; paths that leave the release; the atomic rewrite of the pointer and the stub's reading of it; the migrations and the refusal of newer data; the preflight with each check failing; the lock against a going run.
- **Docker, a fresh host** (`fresh`, as in ThreadSafe): a PHP with 5 seconds and 64 MB, Apache, nothing installed. The installer installs 0.1.0; the update moves it to 0.1.1; a deliberately broken 0.1.2 is rolled back; a package with a wrong sum, a package with a path out of the release and a downgrade are refused; the cron address works in every state.
- **The field test:** the owner installs and updates on a real host (work package 10).

## 4. Work packages

1. **Spikes (built, results in section 8):** what the stub and the layout need on common hosts (a home outside the document root, `.htaccess`, opcache after a pointer change, upload limits, a single file that is also a ZIP), read against ThreadSafe's findings ([`PHASE7.md`](../../threadsafe/docs/PHASE7.md) section 8 and the field test). The plan text is corrected where a spike says so.
2. **The release build (built, section 9):** `tools/build-release.php`, `release.json`, reproducibility, `tools/test-release.php`.
3. **The layout (built, section 9):** `Home` (the pointer), the stub, static files through it, the clone fallback, `data/version.json`, and `<home>/bin/threadcare`, the launcher that the crontab line names (section 8, point 5).
4. **The shared preflight and `doctor` (built, section 9).**
5. **The web installer** and the single file (built, section 9).
6. **The update (built, section 9):** the section on *System*, `self-update`, the steps of 2.5, the migrations, the rollback.
7. **The release workflow,** `CHANGELOG.md`, the first release candidate.
8. **The `fresh` stack and the integration tests** of section 3 (built, section 9).
9. **Documentation (built, section 9):** INSTALL.md (installation from the release, update, rollback), WEB.md, the stack README.
10. **The field test** by the owner on a real host (done, section 9).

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

## 8. Findings of work package 1 (spikes)

**Done 2026-12-15.** `tools/spikes/install/package.php` (packing, a ZIP behind a stub, reading, the pointer) and `tools/spikes/install/probe.php` (a probe of a host for the layout, written for old PHP; **for the owner to run on the host of the field test**: put it in the document root and open it, or `php probe.php`). Measured in the `tools` container (PHP 8.4.25, local disk): the numbers say what the PHP part costs, not what a host does. ThreadSafe's findings ([`PHASE7.md`](../../threadsafe/docs/PHASE7.md) section 8) were read in full and hold for ThreadCare too; what the spikes added is below.

1. **The reference PHP has no ZIP extension** (`zip` absent, `zlib` and `phar` present), and a host may have none either. The installer and the update must read a ZIP themselves, with `gzinflate()` from zlib. A reader of the central directory is 25 lines, a writer for the build 30 (the spike has both and they are byte-compatible with `unzip`). ThreadSafe's `ZipReader` and `ZipWriter` (930 lines: resume, ZIP64, parts) are far more than this stage needs and are **not copied**; "copy first" of the plan holds for the design, not for these classes. **Change:** `zlib` joins `json`, `mbstring` and `openssl` in the requirements, in `composer.json` and in the preflight.
2. **The package is small:** 141 files, 1.26 MB, **0.37 MB as a ZIP** (level 9), with the autoloader of `composer install --no-dev`, the connectors not counted. Packing takes 0.6 s, reading and inflating all of it 0 s and 1.1 MB of memory, writing 141 files 0.02 s on a local disk (ThreadSafe saw 2.2 s on the bind mount of Docker for Windows: the extraction still goes in steps that watch the time). **Change** to 2.1: "about 1 MB" becomes "under 0.5 MB with the connectors".
3. **A ZIP behind a PHP stub works only with the offsets shifted** by the length of the stub: put together plainly, `unzip -t` warns ("512 extra bytes at beginning") and a reader that follows the offsets fails; written for the stub's length (the stub padded to a fixed 512 bytes first), `unzip -t` reports no error and the reader returns every entry equal to its file (141 of 141). The stub stops at `__halt_compiler();`, and the ZIP behind it is never parsed as PHP.
4. **The pointer** is replaced by `rename()`, also over a read-only (0444) file, and read with `file_get_contents()`, never included (opcache with `validate_timestamps=0` would keep an old one). It stays `current.php` with a first line that ends the script (`<?php http_response_code(404); exit; ?>`) and the data as JSON after it; included as a web request would, it ends at once. **Change** to 2.2: the format of the pointer.
5. **Two places of the program name the directory of the running release** and must go through the pointer: `public/index.php` and `bin/threadcare` both take `vendor/` and `data/` from `dirname(__DIR__)`. And **the crontab line** that the page *System > Cron* proposes (`SitePages`) names `bin/threadcare` by its path: a path inside `releases/0.1.0/` would stop working at the next update. **Change** to work package 3: `<home>/bin/threadcare`, a launcher that reads the pointer as the web stub does, and the page proposes that path. `Html::asset` (`?v=` from the file's time) keeps working, because the stub serves the files of the active release.
6. **The connector packages** (`dist/`) are read by no code of the web application; they are files for a person to install on a site. A release builds them with `tools/build-connector.php` (which uses `PharData`, so the build host needs `phar`) and carries them; `INSTALL.md` stops asking people to build them.

**Left for the field test,** with the probe: `open_basedir`, whether the parent of the document root is writable, the upload limits and opcache of the real host, the cost of a PHP process for each static file (the interface has `app.css`, `app.js`, the favicon and eight fonts; with `immutable` and `?v=` each is fetched once per version, and the copy into the document root stays the fallback).

## 9. As built

### Work package 2: the release build

`src/Release/`: `ZipWriter` and `ZipReader` (zlib only; the writer is deterministic and takes a base for the offsets behind a stub, section 8 point 3; the reader follows the central directory and refuses an unsafe name - `..`, absolute, backslash, drive letter, control characters -, a link, an encrypted or unknown way of packing, twice the same name, more than 5000 entries or 128 MB, and checks every entry against its CRC-32 when it is read), `Manifest` (`release.json`: program, version, `dataFormat`, SHA-256, size and mode of every file; `problems()` names a file that is missing, different or not listed), `ReleaseBuilder` (the program, `vendor/` of a `composer install --no-dev`, the two connectors as archives under `connectors/`, the user documents, the version stamped into `Version::CURRENT`; sorted names, the fixed time 2026-01-01, modes 0644 and 0755 for `bin/threadcare`), `Package`, `PackageException`. `Version::DATA_FORMAT` (1) is new.

`php tools/build-release.php --version=X.Y.Z [--out=dist/release]` makes the `vendor/` in a clean temporary directory (`composer install --no-dev --optimize-autoloader --no-scripts`, from `composer.json` and `composer.lock` and nothing else of the checkout), builds, and writes `threadcare-X.Y.Z.zip` and `SHA256SUMS`. `php tools/test-release.php` builds twice (the bytes are the same), checks the package against its manifest, unpacks it into a clean directory and starts the command line and the web interface (PHP's own server, `public/` of the unpacked release) from there. A release of the present state is 151 files and 0.39 MB.

Decisions taken while building: the connector archives in a release are made by the new writer, so they are reproducible; `tools/build-connector.php` (PharData) stays as it is for the stack and may use the same code later. `composer.json` now requires `ext-zlib` (`composer.lock` refreshed with `composer update --lock`, no package changed). The installer (work package 5) adds the stub in front of the same bytes: only the base of `ZipWriter` differs.

Proof: `ZipTest` and `ReleaseTest` (45 tests: read back, same bytes, `unzip -t`, behind a stub with and without the shift, every unsafe name, a link, a damaged entry, an encrypted one, what a release holds and leaves out, the stamp, the connectors, a changed, a missing and an extra file); `php tools/test-release.php` (11 checks) in the tools container.

### Work package 3: the layout

`stub/index.php` (the stub of the document root; the installer writes the path of the home into its first line), `stub/threadcare` (the launcher, `<home>/bin/threadcare`) and `src/Release/Home.php`, `DataVersion.php`. Both small files read the pointer as text with no autoloader and say so in plain words when there is no release to start; the stub also serves the static files of the active release: a whitelist (`app.css`, `app.js`, `favicon.svg`, `fonts/<name>`), `Content-Type`, `ETag`, `Cache-Control: public, max-age=31536000, immutable` when the request has `?v=` and `no-cache` without it, 304 for a browser that has the file. Both define `THREADCARE_HOME`; `public/index.php` and `bin/threadcare` take `data/` from it (`THREADCARE_DATA` still wins) and find their own program by their place (`dirname(__DIR__)`), so a release needs no change when it is moved. From a clone nothing is defined and everything works as before.

Changes against the plan above: **the pointer holds the release only**, not its path (`releases/<release>` is derived, so a moved home needs no change and a path in the pointer cannot be made to point anywhere); `Html::asset` asks for the files of a release with `?v=<version>` (from a clone still with the time of the file); the crontab line of *System > Cron* names `<home>/bin/threadcare` (`Home::command()`), which survives an update; the launcher needs no special handling of the shebang line of the real command (PHP skips it in an included file).

`data/version.json` (`{"dataFormat": 1, "program": "X.Y.Z"}`): both entry points call `DataVersion::guard()` first; data of a newer format, or a file that cannot be read, stops the web interface (500 with the reason) and the command line (exit 1) before anything is touched. A missing file is written (only when `data/` exists and is writable; a failure to write is no error); **an existing file is never rewritten at the start**: moving `program` forward belongs to the update with its migrations (work package 6).

Proof: `HomeTest` and `DataVersionTest` (15 tests: the pointer is replaced by rename also over a read-only one, ends the script when fetched as a page, a bad pointer names nothing, only a version names a directory, the stub is still PHP with the home in it, the launcher starts the active release and says when there is none, the formats); `php tools/test-release.php` (now 27 checks) builds two versions, lays them out as the installer will (home with `releases/`, pointer, launcher, a document root with the stub only), runs the command line and the web interface through them, serves the static files (type, immutable, 304, fonts, nothing outside the whitelist), switches the version by rewriting the pointer and back, and refuses newer data on both entries; `web-run-test.sh` (40 ok) shows that a clone works as before.

### Work package 4: the shared preflight and `doctor`

`src/Release/Preflight.php` and `Check.php`: `Preflight::facts($home, $data)` reads what this PHP and these directories allow, `Preflight::run($facts, ...)` turns facts into a list of checks, each `ok`, `warning` (it goes on, but look) or `failure` (it must not go on), with what it found and what to do. Working on facts is what lets every case be tried without a host that has it. The checks: PHP 8.4 or newer; the extensions `json`, `mbstring`, `openssl`, `zlib`; reaching the sites (`allow_url_fopen` on and an `https` stream, which is how `StreamTransport` reads them); the home and `data/` writable (a `data/` that does not exist yet is fine when its parent is writable); `open_basedir`, which must contain both; free space (about 50 MB for a second release, warning); time per request (under 20 s, warning), memory (under 64 MB, warning), the upload limit against a release (under 1 MB, warning). `threadcare doctor` prints them, with the advice under a line that is not ok, and exits 1 when something failed. The installer (work package 5) and the update (6) call `Preflight::run` the same way and add what only they can ask: the installer that `data/` cannot be fetched through the web, the update the requirements that the new release brings.

Left out of the plan's list: the rewrite of the cron address (a shell cannot see what the web server rewrites; the installer tests the address through the web) and anything about opcache (the pointer is read as text, so it does not matter).

Proof: `PreflightTest` (12 tests, one per check and for the sizes, plus this host) and one test of the command; `php bin/threadcare doctor` in the tools container.

### Work package 5: the web installer

`src/Release/Installer.php` (the pages and the steps), `InstallerBuilder.php` (the file), and `tools/build-release.php`, which now also writes `threadcare-install.php` and lists it in `SHA256SUMS`. `ReleaseBuilder::build()` takes the length of what the ZIP lies behind, for the offsets.

**The file.** A PHP program in front, the release as a ZIP behind it. The program is the classes the installer needs (`PackageException`, `ZipEntry`, `ZipReader`, `Manifest`, `Check`, `Preflight`, `Home`, `Installer`), copied from `src/Release/` into bracketed namespace blocks (no autoloader), then `exit(Installer::main(__FILE__))` and `__halt_compiler();`; the ZIP starts right behind it and the reader follows its central directory. The program does not depend on the version, so two builds are the same bytes. It is 0.44 MB, and `php -l` and `unzip -t` both accept it.

**The pages.** Every request is a POST that carries the key; nothing is kept in a session. (1) The key: on the first call the installer writes `threadcare-install-key.php` next to itself (a first line that ends the script, then `ThreadCare installer key: <20 hex digits>`, mode 0600) and asks for what it holds; a wrong key waits 0.7 s and is refused, and a connection that is not HTTPS gets a notice. (2) What the host allows: the preflight for the proposed home (`../threadcare-home` when the parent is writable, else `../private/threadcare-home` when that directory is there and writable (section 9, work package 10), else `threadcare-home` inside the document root, which is closed with an `.htaccess` and an empty `index.html` and said so), the home can be changed and checked again. (3) The installation, in steps: the checks again, the package against its manifest, the document root must hold no `index.php`, `index.html` or `.htaccess` (the installer does not overwrite a site), no installation in that home yet; then the files are written into `releases/<version>.partial` as long as the time budget of 2.5 s lasts, **at least one file per request**, and the page carries on with a form that submits itself (a button where JavaScript is off); the state is `install-state.json` in the home. (4) The finish: the directory is renamed to `releases/<version>`, `data/` (0700), `updates/` and `bin/` are made, the launcher is copied to `<home>/bin/threadcare`, the stub with the path of the home and the `.htaccess` of `public/` (which a package carries as `stub/htaccess`; with a `RewriteBase` when the installer lies in a subdirectory) are written into the document root, the pointer is written last. (5) The installer asks its own address and says whether it answers with the setup page (a host that does not reach itself gets a note, not a failure), removes itself and its key file (or names what to remove), and leads to ThreadCare. What comes next is said there: the setup page names the key file, *System > Cron* the address to call (section 9, work package 10). A failure on the way takes the half-unpacked release back and says what stopped.

**Decisions taken while building.** (a) The installer parses only on PHP 8.4 or newer, because the classes it carries use its syntax; on an older PHP the person sees PHP's own syntax error, not our message. The alternatives were `eval` of embedded code (which security scanners of hosts flag) and a file written to the temporary directory (which `open_basedir` may forbid); the header of the file and INSTALL.md say PHP 8.4. (b) The key is made by the installer and read from a file, instead of being asked for on the first page and chosen by the person, so that only someone with access to the files of the host can continue. (c) A subdirectory install needs `RewriteBase`; the installer writes it from `SCRIPT_NAME`. (d) The setup of ThreadCare itself (its own key and password) stays as it is: the installer ends where the setup page begins.

**Added after a security review.** (a) A home inside the document root (the installer's directory, or the server's `DOCUMENT_ROOT` above it) is proved closed before the first file is unpacked: the installer writes a test file into `data/` and asks for it. If it comes back, the installation is refused. If it does not, that counts only when a second file that must come back does; on a host that does not reach itself the person is shown the address and asked to look. Before this, such a home relied on `.htaccess` alone and was readable on nginx. The home must be given as a full path. (b) A package has no `public/.htaccess`: that file reopens `public/` of a checkout and would have reopened the one of a release below a web root. And `public/index.php` answers 404 when it is asked for directly inside `releases/` of a home, for servers that read no `.htaccess`. Both were tried on Apache with `AllowOverride All` and `None`.

Proof: `InstallerTest` (25 tests: the key and its file, wrong keys, the check page, a home inside the document root, the whole installation one file per request, the unpacked files against the manifest, `RewriteBase`, an address that cannot be asked or answers wrongly, a document root that holds a site, an installation over another, a damaged package, the file is PHP with a ZIP behind it); `php tools/test-release.php` (now 46 checks) puts the installer into an empty document root on PHP's built-in server with four workers and follows its pages with a real client: wrong key, the checks, the steps, the removal of the installer, the layout, the setup page of the new installation, its static files, `doctor` of its home. Not yet tried: Apache with `.htaccess`, a host that is slow at writing, a home inside the document root on a real host (the field test, work package 10).

### Work package 6: the update

`src/Release/SelfUpdate.php` (verify, unpack in steps, switch, roll back), `HealthCheck.php` (does the new release answer), `Migrations.php` (none yet), `src/Web/UpdatePage.php` (*System > Update*), and `threadcare self-update <package> --sha256=<sum> [--downgrade] [--no-check]` and `threadcare self-update --rollback`.

**As planned in 2.5, with these points settled while building.** (a) Beginning an update and going back ask for the password and a code of the second factor again (throttled like a login): a release is code that will run on the host, so a session that was taken over must not be enough. The command line asks nothing; who can run it can replace the files anyway. (b) The package is copied first, and the copy is what is verified and unpacked. (c) The requirements of the new release are read from the `composer.json` in the package, so nothing of it runs for the preflight. (d) Migrations run in `DataVersion::guard`, that is at the first start of the new release, as 2.6 says and not inside the switch as step 4 of 2.5 reads: only the new release has their code. The health check is that first start. (e) Before the switch `data/` is copied to `data/update-backup/`, without sessions, the history of runs, the known vulnerabilities and logs; the two newest copies are kept. (f) The health check asks `?health=<token>` at the address of the web interface; the token is valid for two minutes and deleted after the answer, and without it the address says 404. On the command line it starts `self-check` through the launcher of the home. (g) The switch holds the lock of the cron address, so a cron call during it answers *busy*.

Proof: `SelfUpdateTest` (18 tests) and `php tools/test-release.php`, which updates the installation its installer made: through the web pages with login, second factor and upload (wrong password, wrong sum, the switch with its own check, data kept), a release that answers 500 and is rolled back by itself, going back from the page, and update and rollback on the command line. Not tried: Apache with opcache, and a host that does not reach itself (the field test, work package 10).

### Work package 7: the release workflow

- `.github/workflows/release.yml`: one job checks the tag and the notes, runs `composer check`, builds, and runs `tools/test-release.php --against=<the built files>`; a second job, the only one with write permission, publishes.
- Tried locally as `0.1.0-rc.1`: the tag and notes step with a matching tag, a tag without notes, a tag of another version and a malformed one; the release test against the built files, and against an altered one, which fails.
- The workflow itself first runs when the owner pushes the tag `v0.1.0-rc.1`; that push is what makes the first release candidate.

### Work package 8: the fresh host

- The service `fresh` (profile `fresh`): `php:8.4-apache` with the limits of `web-small`, its `/var/www` in a volume of its own, which the `tools` container sees as `/fresh`.
- `tests/stack/fresh-test.sh` runs `tests/stack/fresh-test.php`: everything of section 3, and of the acceptance criteria 2 to 6. It is a script like the other stack tests and not part of `composer test:integration`, because it starts from an empty volume.
- "A cron call during the switch leaves" is proved from both sides of the lock that the switch holds: the switch is refused while the lock is taken, and the address answers `busy` while it is taken.
- Passed at the first run; nothing in the program had to change for it.

### Work package 9: the documentation

- INSTALL.md: installing from a release (the installer, the home, the keys), from a clone, the connectors from the package, the new version and going back, what is not yet known. README.md has the state of the project and the link.
- WEB.md and the stack README already had their parts (*System > Update*, `fresh-test.sh`) from packages 6 and 8.
- The plan said the Update page tells the connector versions of a release. It does not, and nothing needs it yet: the text of 2.8 is corrected and INSTALL.md names the place of the archives.
- What INSTALL.md describes was tried by the tests of packages 5, 6 and 8 and on no real host: that is work package 10.

### Work package 10: the field test

- First start of the installer on a real host with a hosting panel: `open_basedir` allows the document root, `private` beside it and the temporary directories, not their parent. Asking about the parent printed warnings before the headers, and the proposed home was one PHP may not use.
- Changed: the preflight asks only about paths that `open_basedir` allows, the installer proposes `private/threadcare-home` there, and drops stray output before it sends its headers. The host of `fresh-test.sh` now has `open_basedir`, so installation, update and rollback run under it; the two checks of the proposal failed before the change.
- The last page of the installer no longer explains the setup key and the cron job: the pages of ThreadCare say both, and its cron command only showed the address and ran nothing.
- The crontab line of *System > Cron* ran `threadcare cron`, which only prints the address: nothing was ever read that way. `threadcare cron run` does the work of a call, through `Schedule/Tick`, which the address uses too.
- `0.1.0-rc.1` can still be installed on such a host: type the home in `private` by hand.
- `0.1.0-rc.2` was released with these changes, and on that host the update from rc.1 to rc.2 through *System > Update* worked, with the check of the new version by the host itself.
- On that host a cron job that fetched the address did not find the host's own name; an entry in `/etc/hosts` helped. Fetching the address then worked. INSTALL.md names this and the command, which needs no name.
- The crontab command of rc.2 worked there too. With this the field test is done. Not tried on a real host: rolling a release back, and a home inside the document root.
