# Stage 8: security updates

Status: built (2026-12-26), all six packages; not yet tried on a real site. The decisions of section 8 are taken.

ThreadCare shows the known vulnerabilities of what is installed on the sites, and a security update need not wait as long as any other.

## 1. What there is

ThreadCare does not know whether an update fixes a vulnerability. Every version waits the days of its site (*Days a version waits*, [stage 3](PHASE3.md)), and neither WordPress nor Joomla is known to mark an offered update as a security update in what the connectors read (not verified in every update feed).

## 2. What others do

The Joomla plugin HTProtect (read on 2026-12-24 from <https://htprotect.org/en/documentation>, its changelog and its CVE page) keeps a list of vulnerable extensions of its own, downloads it as a signed feed and compares it with what is installed: CVE entries, vendor and product where there is no CVE, and the word of a vendor who calls an update a critical security update. It installs security updates at once. No address or licence of that feed is documented for others, so ThreadCare must not use it without the vendor's consent. It covers Joomla only.

## 3. Idea

- ThreadCare reads a public source of known vulnerabilities and marks the pending updates that fix one.
- A marked update is shown as such (overview, *Updates*, mails) and can have its own waiting time, 0 by default once a site turns this on. The kind (patch, minor, major) still decides what runs by itself.
- Sources to look at: the National Vulnerability Database (public; the Joomla project publishes its CVEs there), and for WordPress a service such as Wordfence Intelligence or Patchstack (terms not checked).
- The list is fetched and matched in ThreadCare; nothing about the sites leaves it.

## 4. Before a plan: a spike

1. How many of the components of real sites can a CVE entry be matched to, with a version range, and how often wrongly? Names and versions of real sites stay out of the repository.
2. What the sources cost, what their terms allow, and whether they can be fetched without sending anything about the sites.
3. Whether vendors mark security releases in their update feeds in a way the connectors can read.

Without a good match rate the simpler way remains: a shorter waiting time for patches than for minor updates.

## 5. Sources looked at (2026-12-26)

A first look, with a handful of requests; no spike yet.

| Source | Run by | Seen |
|---|---|---|
| [EUVD](https://euvd.enisa.europa.eu/) | ENISA, European Union | `api/search?assigner=Joomla` on `euvdservices.enisa.europa.eu` gives 957 entries, without a key; an entry names vendor, product and affected versions in fields of their own |
| [Vulnerability-Lookup](https://vulnerability.circl.lu/) | CIRCL, Luxembourg | answers without a key, by CVE id and by vendor and product; holds the CVE records as published; open source |
| [NVD](https://nvd.nist.gov/) | NIST, United States | 957 entries for `sourceIdentifier=security@joomla.org`, with the same structured fields |
| [CVE list](https://github.com/CVEProject/cvelistV5) | CVE programme, on GitHub | complete, but files only, nothing to search |
| [HTProtect feed](https://htprotect.org/en/joomla-vel-feed.xml) | the maker of HTProtect | 60 entries, reaching back one week; versions only in the text. The owner does not take it as reliable enough |

- **Proposed way:** ThreadCare asks the EUVD, keeps what it got, and matches it itself; Vulnerability-Lookup stands in if the EUVD does not answer. No service of its own is built.
- **Where the data comes from** stays the CVE programme, which the United States pay for, whichever copy is read. A European copy only makes the fetching independent of an American server.
- **Joomla:** the entries of the Joomla project give the vendor mostly as a domain and the product by its name (`JoomCCK extension for Joomla`), not the technical name of the extension; the versions are a range in one string (`1.0-6.4.8`). The vendor's address in an extension's manifest could help to match; the connector does not send it today.
- **WordPress:** no single issuer to filter by. A record of Patchstack named the plugin's slug (`packageName`), one of WPScan only its display name. The EUVD was not looked at for WordPress.
- **Not checked:** the terms of use of the EUVD and of Vulnerability-Lookup, their limits, and how complete and how quick they are.

## 6. Plan

### 6.1 What is seen

- **Tile of a site:** a mark with the number of known vulnerabilities of what is installed there; such a site counts as needing attention.
- **Below the tiles:** the newest findings, as the latest activities are listed.
- **A page of its own, *Security*:** every finding with its severity, product, affected versions, the sites concerned and where it stands: *update ready*, *no update offered*, or *gone* once no site has an affected version. A link leads to the published record.
- **Source:** every finding names where it comes from, on the page and in the mail; where several sources report the same, all of them.
- **Does not apply:** a finding can be hidden for a site, and shown again. A wrong match would otherwise stay for good.

Only what matches something installed is listed, not the database. A finding without an offered update matters most: nothing tells of it today.

The pages say that nothing found does not mean safe: matching goes by names, and not every vulnerability has a record.

### 6.2 How

- The cron address fetches new and changed entries every few hours (six, unless the limits found by the spike ask for less often) and keeps them in `data/`. A request names the issuer and a date, never anything about the sites.
- When the source does not answer, what was fetched stays, and the page says how old it is.
- Each source sits behind the same interface and gives entries of one shape. Another one can take its place, or several can be read side by side; what they report under the same CVE id is one finding. Matching, pages and mail do not know which source it was.
- A match needs the product and an installed version within the affected range. A range that cannot be read is shown as *unsure*, not dropped.
- Vendor and product names are matched against names of components; where that needs help, a table in the repository maps the one to the other (public names only).

### 6.3 Mail

A mail goes out at once, not with the next summary, when a finding concerns a site for the first time, and again when an update for it is offered that was not there before. What one fetch or reading brings is told in one mail, so the first fetch sends one and not many. The summary names what is still open.

### 6.4 Work packages

1. **Spike.** Sections 4 and 5: match rate on real sites, wrong matches, terms of use and limits of the EUVD and Vulnerability-Lookup, WordPress. Ends with a go, a change of this plan, or a stop.
2. **Sources.** The interface, the EUVD behind it, several of them merged; fetch, store and age of the entries; unit tests with recorded answers.
3. **Matching.** Names and version ranges; the connectors send the vendor's address if the spike shows it helps (new connector versions).
4. **Web.** Mark, list below the tiles, page *Security*, *does not apply*.
5. **Mail and rules.** The mail at once and the findings in the summary; a waiting time of its own for security updates.
6. **Proof and documentation.** WEB.md, CONNECTOR.md, CHANGELOG.md, AGENTS.md; a try on real sites.

### 6.5 As built

**Package 2** (`src/Security/`): a source gives pages of entries (`Source`), `EuvdSource` reads one issuer, `Vulnerabilities` keeps them in `data/vulnerabilities/`, one entry a line, and merges what several report under one CVE id. The sources are the EUVD with the entries of Joomla and of Wordfence; Patchstack and WPScan are not read, as in the spike. A first read of all 13 374 entries of Wordfence took 14 calls of the cron address; after that a source is asked every six hours for what changed. Its memory stays small: only the entries a caller wants are kept (34 MB at most in the trial).

**Package 3:** `Matcher` matches the inventories of all sites at once, with the keys of `Names` and the versions read by `Range`. It gives the findings for the installed versions, whether they are sure, and whether the offered update leaves the affected versions. On the readings of the spike it found nothing, as the spike did; on made-up outdated versions of Joomla, WordPress and two well-known extensions it found them. One of those was only found after a rule for the short form in parentheses, as `(LPN)`: missed ones are the open risk. Not built: the connectors do not send the vendor's address and there is no table of names, as no case has asked for them yet. No site with an outdated extension was tried; package 6 does that.

**Added after first use: one product, several extensions.** The modules and plugins of a Joomla product carry version numbers of their own (all `1.0`, beside a component in `5.2.7`), and were taken for the product in that version. A module or plugin whose element is that of an installed component or package (`com_x`, `mod_x`, `x`) is not judged on a vulnerability that component or package is looked up under: its version alone counts. A vulnerability that concerns the module or plugin only stays with it.

**Package 4:** `Ledger` keeps the findings of the sites in `data/security.json` (since when, over, set aside) and matches again only when a reading or a source has changed; `VulnerabilityPage` is the page *Vulnerabilities* (`?page=vulnerabilities`; called *Security*, as in the plan above, until 1.8.2) and the list below the tiles. A finding that is over stays listed for 30 days. A tile with findings says *Vulnerable* where it would have said *Up to date*.

**Package 5:** `Notifier` sends the mail of 6.3 once every source has been read through, and notes on each finding what it told. `Rules::securityNow` lets `Planner` take an update that ends a known vulnerability without the waiting days; the window, the day's pause after a run, the backup and the choice of kinds hold as before. The mail goes out with the next call of the cron address after the finding appears.

**Package 6:** `tests/stack/security-test.sh` walks the whole way on the test sites, with a stand-in plugin instead of a vulnerable one. It showed that the EUVD now and then does not answer a page (about one in 25), so that a first read of over a hundred pages is stopped several times: in the middle of a read it is asked again after 5 minutes, not after an hour. The first read then takes about an hour with a cron call every few minutes, or longer with rarer calls. The connectors and the protocol are unchanged.

**Added after package 6:** what a source withdraws is not among its changes. So once every 30 days a source is read in full again, and what it no longer has is removed. A read that is broken off removes nothing, and one that misses more than a tenth of what is kept is taken as the source's fault. That is some 145 requests a month; the EUVD offered no list of ids alone.

**Added later: the NVD as a second service.** *System > Vulnerabilities* chooses one or both (`data/vulnerability-sources.json`, the EUVD until changed). Without a key the NVD allows 5 requests in 30 seconds, so ThreadCare waits 6 seconds between two; pages of 500 entries keep the memory small. It carries the same records of the two issuers, with the affected versions in structured form; in a first read it gave the same entries for the Joomla core as the EUVD, and 13,135 of Wordfence's records against 13,374 there. Entries of both meet by their CVE id. While a newly chosen service is being read, no finding counts as gone. The NVD asks applications to say that they use its API without being endorsed by it.

## 7. Risks

- **Wrong matches** make the marks worthless after a while. The spike measures them before anything is shown.
- **Missed ones** may be trusted as safety. The pages say what a list cannot promise.
- **The source** changes or goes away: it sits behind the interface of 6.2, so another can take its place.

## 8. Decisions (2026-12-26)

1. **Waiting time:** a security update goes at once, once a site turns this on. The kind (patch, minor, major) still decides what runs by itself.
2. **Mail:** at once for a new finding and for an update that has become available for one, and named in the summary while it is open.
3. **Marks:** every severity marks a tile.
4. **WordPress:** Joomla first, and WordPress after it if the spike finds no good source for it.

## 9. Spike, as far as it went without real sites (2026-12-26)

Code: `tools/spikes/vuln/` (`fetch.php` keeps the entries of an issuer from the EUVD, `match.php` matches the readings of an instance against them).

**Terms and limits**

- **EUVD:** no terms or limits of its own for the interface were found, and its API page did not load. ENISA's [legal notice](https://www.enisa.europa.eu/about-enisa/legal-notice) allows reproduction where the source is named: ThreadCare names it beside every finding.
- **Vulnerability-Lookup (CIRCL):** 20 requests a minute without a key; asks not to mirror the data set by enumerating, to synchronise with `since=`, and to name a contact in the `User-Agent`. The licence is that of each source (CVE: CC BY 4.0).

**Joomla** (957 entries, all fetched)

- 926 name a product, 295 products of 94 vendors; 84 vendors are a domain.
- The versions read as `from-to` almost everywhere (9 shapes in all). One entry often has several ranges.
- `fromDate` narrows a request, so only what is new need be fetched.

**WordPress** is in the EUVD as well, under three issuers: Patchstack (21 419 entries), Wordfence (13 374) and WPScan (6 910). The ranges read as `0 <3.7.2` or `0 ≤4.18.3`. In samples of 500, the references named the plugin's directory in 455 (Wordfence), 211 (Patchstack) and none (WPScan); the rest goes by name. So no second source is needed, and decision 4 can be taken as "both", once matching has been measured. 41 700 entries are too many to take whole: what to fetch at first is open.

**Measured on the sites of one instance** (8 sites, names left out here):

- **Joomla** (4 sites, 343 components without translations): 22 have a record of any version; no installed version lies in an affected range. The matched names were looked through by hand and were right.
- **The first run had 6 findings, all wrong:** a plugin that connects one product to another carries the other's technical name. So the technical name of a plugin does not count, only that of a component, package, library, module or template, and the one a record names in parentheses, as `(plg_system_...)`. The latter also found a match that had been missed.
- **WordPress** (4 sites, 80 components), against all 13 374 entries of Wordfence only: 25 have a record of any version; no installed version lies in an affected range. Patchstack and WPScan were left out to keep the fetching small.
- **The first WordPress run had 7 findings, all wrong:** a theme and a plugin share a name, so a record about a theme matches only themes. A part of a name after ` - ` is often the product an add-on extends, and an add-on's record also links into that product's code: names are not split, and only the plugin directory a record names most counts.
- **Not measured:** how many vulnerabilities are missed. A search for similar names showed no further one; a product recorded under a quite different name would not show.

**Open:** the go or stop of package 1. Seen so far, matching is good enough to go on: no wrong finding after the rules above, which packages 3 and its tests have to keep.
