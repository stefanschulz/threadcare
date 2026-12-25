# Stage 3d: stopping update runs

Status: built (2026-12-25), with the proposals of section 4.

## 1. Why

Runs started together for several sites cannot be stopped. When the first of them shows that something is wrong, the others still go on, each with a backup of its own, and each has to be ticked off if it fails the same way.

## 2. What stopping does

Stopping never interrupts a component that is being updated: a site is not left half changed. It only keeps the next thing from starting.

| Where the run is | What happens |
|---|---|
| checking, reading, waiting for the backup | the run ends; nothing was changed. A backup already asked for is finished by ThreadSafe. |
| a component is being updated | that component is finished and checked as usual; those still waiting are skipped with *Stopped before it started*. A Joomla core update counts as one component, both steps. |
| between two components | the waiting ones are skipped, the run is closed |

A run stopped before any change ends as *refused*, with the reason *Stopped by hand*. A run stopped later ends as *done*, or as *failed* if the running component fails: then it blocks the site like any failure. A stopped run sends no mail of its own.

The same holds for runs started by the rules. Stopping does not switch the rules off.

## 3. How

- The request to stop must not get lost: a step holds the lock of the site and saves the run when it ends, over anything written meanwhile. So the request is a mark of its own beside the run (`data/runs/<site>/<run>.stop`), written without the lock, read by the runner before it starts anything, and removed when the run ends.
- **Buttons:** *Stop* on the page of a running run. *Stop all waiting updates* on *Updates*, for every run that is going. Both ask for no password, as starting a run does not.
- **Activity:** `run.stop`, with who asked.

## 4. Decisions to take

1. **The state of a run stopped after a change.** *Done* with skipped components (proposed: no new state, nothing to tick off), or a state of its own, *stopped*.
2. **Command line.** `threadcare stop <id> <run>` as well (proposed: not now).

## 5. Work packages

1. **Runner.** The mark, its effect in each step, the activity; unit tests for the three places of section 2.
2. **Web and documentation.** Both buttons; WEB.md, CHANGELOG.md, AGENTS.md.
