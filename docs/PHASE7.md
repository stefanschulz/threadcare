# Stage 7: updates whose package cannot be had

Status: idea (2026-12-21), not planned in detail; for the version after 1.0.0. The owner decides whether and when.

An update that is offered but cannot be downloaded must not stop the update of everything else on the site.

## 1. What was found

The stack test `tests/stack/auto-test.sh` showed it: `tests/stack/fixtures/tc-backend-only.php` offers an update of itself with an empty package, as a paid plugin does whose licence or download key is missing. A run that takes it in fails at it with *Update package not available*, and the rules of [stage 2](PHASE2.md) (section 3, *Failure*) stop all updates of the site after a failed one: here two themes and the WordPress core were left alone. The backup is held, the site is blocked and a mail goes out, as for a real failure.

On a real site this means: one plugin with an expired licence makes every automatic run of that site fail at the same place, and everything behind it in the run never comes. The site is not damaged (nothing was installed of the failed one), but it is blocked, and the administrator has to take the plugin out of the rules by hand (*never*) to get the others updated again.

The stack test no longer runs into it: it switches the plugin off for its time. Nothing in ThreadCare changed for this.

## 2. Idea

An offer without a package is not a failure of an update, it is a component that cannot be updated now.

- The connector says in the inventory whether the package can be had. WordPress: `package` of the entry in the `update_plugins`, `update_themes` and `update_core` transients is empty. Joomla: to be looked at, an extension whose update site wants a download key and has none. Components of an older connector say nothing, and ThreadCare treats them as before.
- A component without a package is not taken into a run, by hand or by rule. It is shown as *Cannot be updated: no package (licence or download key?)* in the overview, on the page of the site and on *Updates*, and is not counted as due in the mails.
- If a package turns out to be missing only in the run (a connector that did not know), the item is *skipped* with that reason, not *failed*; the run goes on with the next item and ends *done*. No site is blocked and no failure mail is sent for it.
- A real failure (the updater reports an error after it began, a check of the site that fails) stops the run as before.

## 3. Questions for the plan

1. Is *skip and go on* right for every kind of error "no package", or only when the connector said so beforehand? A package that could not be downloaded half way is not the same as one that was never offered.
2. Does the protocol get a new field in `Component` (and a version for it), or is a flag `offered` with a reason enough? An old ThreadCare must still read a new connector.
3. The activity shows a skipped item as what it is; it needs its own event (`run.skipped`?) or a field in `run.done`.
4. Joomla: what the connector can know about a missing download key without downloading.

## 4. Work packages (sketch)

1. The protocol and the connectors: they say what cannot be had (Joomla 0.3, WordPress 0.4).
2. The runner: such components are not taken in; one that turns out so in the run is skipped.
3. The pages and mails: how it is shown, and what is no longer counted as due.
4. Proof: the fixture plugin of the stack becomes the test of it, and `auto-test.sh` takes it in again. Documentation.
