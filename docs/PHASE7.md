# Stage 7: updates whose package cannot be had

Status: idea (2026-12-21, corrected 2026-12-24), not planned in detail. The owner decides whether and when.

ThreadCare should say beforehand that an offered update cannot be downloaded.

## 1. What there is

An update whose download fails is *skipped*, not *failed*: the run goes on, and the rules do not take that version again ([stage 3](PHASE3.md), 2.3). ThreadCare knows such a failure by the words of the message. Until WordPress connector 0.3.2 an offer without a package (*Update package not available*, a paid plugin without a licence) was not known so and stopped the run; the messages are also in the language of the site. Since 0.3.2 the WordPress connector says it in words of its own.

Joomla's messages are in the language of the site too, and its connector says nothing of its own: a failed download on a site that is not in English may stop the run. Not tried.

## 2. Idea

- The connector says in the inventory whether the package can be had (WordPress: `package` of the offer is empty; Joomla: to be looked at).
- Such a component is not taken into a run, is shown as *Cannot be updated: no package (licence or download key?)*, and is not counted as due.

## 3. Questions for a plan

1. Does the protocol get a new field in `Component`? An old ThreadCare must still read a new connector.
2. Joomla: how the connector recognises a failed download in every language, and a missing download key beforehand.