# Phase 0 - Spikes before stage 1

Status: **in progress.** Spike 1 is done, spikes 2 to 5 are open.

| # | Question | State |
|---|---|---|
| 1 | Does somebody continue Panopticon (AGPL) as a community project? If so, compare before building. | **done: no** (2026-12-12) |
| 2 | Joomla 5 and 6: read the inventory and update an extension and the core from a plugin of one's own, within the limits of a web request. | open |
| 3 | WordPress: the same for core, plugins, themes and translations. | open |
| 4 | Paid extensions with download keys: does the system's updater work with the keys stored on the site? | open |
| 5 | An update that dies halfway (time limit, memory): what state is left, and how is it recognised? | open |

The Docker sites for spikes 2 to 5 are described in [tests/stack/README.md](../tests/stack/README.md). Throw-away code of the spikes goes to `tools/spikes/`.

## Spike 1: a continuation of Panopticon

### Result

**Nobody continues it, as far as could be seen on 2026-12-12.** There is nothing to compare with, so ThreadCare goes ahead as its own project. The news is four days old: look again before stage 1 starts.

### What was announced (2026-12-08)

- Akeeba Ltd declared Panopticon end of life, effective immediately, together with three other products ([announcement](https://www.akeeba.com/news/1792-software-discontinuation-notices-december-2026.html)). The reason given: the time it takes to handle issues found with AI is not justified for software with few users.
- The [repository](https://github.com/getpanopticon/panopticon) is archived and read-only since that day. Its README calls 2.6.0 the final release and rules out a paid version, citing the EU Cyber Resilience Act.
- The [organisation](https://github.com/getpanopticon) has four repositories, all archived: the application, the Joomla connector, the connector for Joomla 3, and the WordPress connector. All under the AGPL.

### What was looked for

- **Forks:** the forks made from 2026-12-08 on that were checked are bare copies, with the same last push as the original. None of the forks that were read states that it takes over.
- **Takeover:** no announcement by Akeeba or anybody else was found.

### Limits of this check

- The GitHub discussions did not render, so a thread about a fork could have been missed. Only two pinned titles were readable.
- The list of forks (30) was read in part.
- Not examined: how long the container images and update servers stay reachable.

### What it means for ThreadCare

- The connectors of Panopticon are a **reference** for spikes 2 and 3: they show how inventory and updates are done in Joomla and WordPress. They are not a base: nobody will follow new versions of the systems with them.
- They are AGPL. GPL-3.0 code and AGPL-3.0 code may be combined, but the AGPL parts stay AGPL, with its duty to offer the source to users over a network. So **read, do not copy**, unless the owner decides otherwise together with the license ([CONCEPT.md](CONCEPT.md) 12.2).
