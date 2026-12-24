# Stage 8: security updates

Status: idea (2026-12-24), not planned. The owner decides whether and when.

A security update should not have to wait as long as any other.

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
