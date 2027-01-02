# Stage 10: a product of several extensions as one

Status: built (2027-01-02, packages 0 to 3), with the decisions of section 7 and what the spike found (section 8). Not yet tried on a real site.

The list of what is installed on a Joomla site shows one product as one line, and its parts when asked for.

## 1. What there is

The Joomla connector reports every extension that does not come with Joomla, and *Installed* on a site's page lists them all, one line each. Many products are several extensions: a component with its plugins and modules. The list gets long, and the part looks as important as the product.

Joomla notes for an extension which package it came with (`package_id`); the connector does not send it. Where a component installs its plugins by its own script, there is no package.

## 2. Done when

- *Installed* shows one line for a package, or a component, with its parts behind it: "+ 5 parts", opened without a script.
- A part with an offer of its own, or without a package to be had, is never hidden.
- A connector that does not send the package gives the grouping by name only.

| In | Out |
|---|---|
| the list *Installed* of a Joomla site | WordPress: a plugin or theme is one thing there |
| | grouping in the update, vulnerability and rule lists |
| | any change to what is updated, or how |

## 3. Design

### 3.1 The inventory

A component may carry `"package": "<id>"`, the id of the package component it came with. It is left out where there is none, or where the package is one of Joomla's own. The protocol number stays: an older ThreadCare reads only the fields it knows.

### 3.2 Which parts belong together

In this order, for each extension that is no package:

1. **Its package,** where the connector names one that is in the inventory.
2. **A shared name,** for a plugin, module or library without a package: it goes under the component whose name its element has (`mod_x`, `plg_system_x` under `com_x`), or, for a plugin, whose name its folder has (`plg_x_other` under `com_x`).

A component belongs under its package by rule 1, and is then the package's part. Where nothing fits, the extension stands on its own.

A package that no extension names, as all do with a connector before 0.6.0, is found by its name too: it counts as the package of the component of that name, and where there is none it gathers the plugins, modules, libraries and languages that carry it. Added after 1.10.0, where such a package stood beside its component, as a second line of the same name.

Last, two lines of one name and version become one, whatever their elements (a second such line was still seen after 1.10.1).

The second rule is a guess. It changes only what is folded together, so a wrong one costs a click.

### 3.3 The list

- The line of a group is the package or component: its name, version and offer.
- Behind "+ n parts": name, kind, version and offer of each, and whether it is disabled.
- A part with an offer stands visible below the line, not folded.
- Under a component's name, the offer in the line is the package's, and the component's where the package has none. Where the package's version is another than the component's, the line says it ("package 1.0.0").
- The number above the list counts lines, and so does *n active* in the facts of the site: a group is one, active where its line is.

## 4. Risks

- A package carries a name or version that says less than its component's ("Package X"). Section 7, 2.
- Two products share an element name and are folded together. Only with rule 2.

## 5. Work packages

0. **Spike.** On a test site, with dummies of our own: what `package_id` holds for a package, for a language pack and after an update of one part; whether a part with an update server of its own gets its own offer. Its results may change 3.
1. **Protocol and Joomla connector.** The field; unit tests, with an inventory from an older connector; a stack test with the dummy package.
2. **The list.** Grouping and view; unit tests.
3. **Documentation.** WEB.md, CONNECTOR.md, CHANGELOG.md, AGENTS.md; a look at real sites.

The Joomla connector gets a new version. The list works before it arrives, by rule 2 alone.

## 6. Why not in the connector alone

The connector could leave the parts out. It reports them all the same: a part can have an offer, be disabled or be named by a vulnerability record, and ThreadCare must know it then.

## 7. Decisions (2027-01-02)

1. **Grouping by name** where there is no package: yes. Without it products installed by a script stay as long as now.
2. **A package's line** carries the component's name and version where the package has exactly one component, else the package's.
3. **"n active"** in the facts of a site counts lines, as the list does.
4. **Vulnerabilities** do not use the package in this stage: stage 8 already judges the modules and plugins of a product by its name.

## 8. The spike (2027-01-02)

Measured on the Joomla 6 test site with a dummy package of a component and two plugins, one plugin with an update server of its own. The dummy was removed again.

- **`package_id`** is set for the component and both plugins to the package's id; the package itself has 0. So do the languages of Joomla's own language pack, `pkg_en-GB`.
- **A part with its own update server** gets its own offer, beside the offer for the package.
- **Updating that part alone** works and keeps `package_id`; its version then differs from the package's.
- **Updating the package** keeps `package_id` and brings all parts to its version.
- **An offer for a package** whose update file names no `<client>` is not linked to the installed package (`extension_id` 0). The connector does not report such an offer. Whether Joomla's own update list shows it was not looked at. It is no matter of this stage.

Nothing of section 3 changes. Not measured: a component that installs its plugins by script (`package_id` is only set by the package installer), and Joomla 5.
