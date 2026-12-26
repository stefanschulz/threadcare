# Stage 8: security updates

Status: planned (2026-12-26), not started. The decisions of section 8 are taken.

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
- **Does not apply:** a finding can be hidden for a site, and shown again. A wrong match would otherwise stay for good.

Only what matches something installed is listed, not the database. A finding without an offered update matters most: nothing tells of it today.

The pages say that nothing found does not mean safe: matching goes by names, and not every vulnerability has a record.

### 6.2 How

- The cron address fetches new and changed entries every few hours (six, unless the limits found by the spike ask for less often) and keeps them in `data/`. A request names the issuer and a date, never anything about the sites.
- When the source does not answer, what was fetched stays, and the page says how old it is.
- A match needs the product and an installed version within the affected range. A range that cannot be read is shown as *unsure*, not dropped.
- Vendor and product names are matched against names of components; where that needs help, a table in the repository maps the one to the other (public names only).

### 6.3 Mail

A mail goes out at once, not with the next summary, when a finding concerns a site for the first time, and again when an update for it is offered that was not there before. What one fetch or reading brings is told in one mail, so the first fetch sends one and not many. The summary names what is still open.

### 6.4 Work packages

1. **Spike.** Sections 4 and 5: match rate on real sites, wrong matches, terms of use and limits of the EUVD and Vulnerability-Lookup, WordPress. Ends with a go, a change of this plan, or a stop.
2. **Source.** Fetch, store and age of the entries; unit tests with recorded answers.
3. **Matching.** Names and version ranges; the connectors send the vendor's address if the spike shows it helps (new connector versions).
4. **Web.** Mark, list below the tiles, page *Security*, *does not apply*.
5. **Mail and rules.** The mail at once and the findings in the summary; a waiting time of its own for security updates.
6. **Proof and documentation.** WEB.md, CONNECTOR.md, CHANGELOG.md, AGENTS.md; a try on real sites.

## 7. Risks

- **Wrong matches** make the marks worthless after a while. The spike measures them before anything is shown.
- **Missed ones** may be trusted as safety. The pages say what a list cannot promise.
- **The source** changes or goes away: it sits behind one class, with a second source to take its place.

## 8. Decisions (2026-12-26)

1. **Waiting time:** a security update goes at once, once a site turns this on. The kind (patch, minor, major) still decides what runs by itself.
2. **Mail:** at once for a new finding and for an update that has become available for one, and named in the summary while it is open.
3. **Marks:** every severity marks a tile.
4. **WordPress:** Joomla first, and WordPress after it if the spike finds no good source for it.
