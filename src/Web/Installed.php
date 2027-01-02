<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Security\Names;

/**
 * The lines of what is installed on a site. On Joomla a product is often several extensions: a package, or a component
 * with its modules and plugins. It is one line here, with its parts behind it (stage 10). Only the list is folded; what
 * is updated, and how, knows every extension.
 */
final class Installed
{
    /**
     * "head" is what the line is named after, "offer" the one whose update stands in the line (null: none), "open" the
     * parts with an offer, which are never folded away, and "folded" the rest.
     *
     * @return list<array{head: Component, offer: Component|null, open: list<Component>, folded: list<Component>}>
     */
    public static function lines(Inventory $inventory): array
    {
        $joomla = $inventory->system === 'joomla';
        $packages = [];
        foreach ($joomla ? $inventory->components : [] as $component) {
            if (self::type($component) === 'package') {
                $packages[$component->id] = $component;
            }
        }

        // which package each extension came with, as far as the connector says
        $packageOf = [];
        foreach ($inventory->components as $component) {
            if (self::type($component) !== 'package' && isset($packages[$component->package ?? ''])) {
                $packageOf[$component->id] = (string) $component->package;
            }
        }
        // a package nothing names (a connector before 0.6.0) takes the component of its own name, as if that had named it
        $named = [];
        foreach (array_diff_key($packages, array_flip($packageOf)) as $id => $package) {
            foreach ($inventory->components as $component) {
                if (self::type($component) === 'component' && !isset($packageOf[$component->id]) && self::nameKey($component) === self::nameKey($package)) {
                    $packageOf[$component->id] = $id;
                }
            }
        }
        // where there is no component of that name, the package itself gathers the parts that carry it
        foreach ($packages as $id => $package) {
            $named[self::nameKey($package)] = $id;
        }

        // every component by its group: the id of its package, or its own
        $groups = [];
        $others = [];
        foreach ($inventory->components as $component) {
            $package = $packageOf[$component->id] ?? null;
            if ($joomla && $package === null && in_array(self::type($component), ['plugin', 'module', 'library', 'language'], true)) {
                $others[] = $component;

                continue;
            }
            $group = $package ?? $component->id;
            $groups[$group][] = $component;
            if ($joomla && self::type($component) === 'component') {
                $named[self::nameKey($component)] = $group;
            }
        }
        unset($named['']);

        // without a package, a part goes under the component whose name it or its plugin folder carries
        foreach ($others as $component) {
            [, $folder] = explode(':', $component->id) + [1 => ''];
            $group = $named[self::nameKey($component)] ?? $named[Names::key($folder)] ?? $component->id;
            $groups[$group][] = $component;
        }

        $lines = array_map(
            static fn (string $group, array $members): array => self::line($packages[$group] ?? null, $group, $members),
            array_keys($groups),
            array_values($groups),
        );
        $lines = $joomla ? self::namesakes($lines) : $lines;
        usort($lines, static fn (array $a, array $b): int => self::order($a['head']) <=> self::order($b['head']));

        return $lines;
    }

    /**
     * Two lines of one name and version are one product, whatever their elements say: one of them is a part of the other.
     * The one with an offer keeps the line.
     *
     * @param list<array{head: Component, offer: Component|null, open: list<Component>, folded: list<Component>}> $lines
     * @return list<array{head: Component, offer: Component|null, open: list<Component>, folded: list<Component>}>
     */
    private static function namesakes(array $lines): array
    {
        usort($lines, static fn (array $a, array $b): int => ($a['offer'] === null) <=> ($b['offer'] === null));
        $kept = [];
        foreach ($lines as $line) {
            $head = $line['head'];
            $key = $head->kind === 'core' ? $head->id : strtolower($head->name) . "\n" . $head->installed;
            if (!isset($kept[$key])) {
                $kept[$key] = $line;

                continue;
            }
            $kept[$key][$head->offered === null ? 'folded' : 'open'][] = $head;
            // an offer that stood in that line for another than its head, its package, stays in sight
            if ($line['offer'] !== null && $line['offer'] !== $head) {
                $kept[$key]['open'][] = $line['offer'];
            }
            array_push($kept[$key]['open'], ...$line['open']);
            array_push($kept[$key]['folded'], ...$line['folded']);
        }

        return array_values($kept);
    }

    /**
     * @param list<Component> $members the package among them, if there is one
     * @return array{head: Component, offer: Component|null, open: list<Component>, folded: list<Component>}
     */
    private static function line(?Component $package, string $group, array $members): array
    {
        if ($package !== null) {
            // a package with exactly one component is known by that component
            $components = array_values(array_filter($members, static fn (Component $c): bool => self::type($c) === 'component'));
            $head = count($components) === 1 ? $components[0] : $package;
        } else {
            $head = array_values(array_filter($members, static fn (Component $c): bool => $c->id === $group))[0];
        }
        $offer = $package?->offered !== null ? $package : ($head->offered !== null ? $head : null);

        $parts = array_values(array_filter($members, static fn (Component $c): bool => $c !== $package && ($c !== $head || ($offer !== $head && $head->offered !== null))));
        usort($parts, static fn (Component $a, Component $b): int => self::order($a) <=> self::order($b));

        return [
            'head' => $head,
            'offer' => $offer,
            'open' => array_values(array_filter($parts, static fn (Component $c): bool => $c->offered !== null)),
            'folded' => array_values(array_filter($parts, static fn (Component $c): bool => $c->offered === null)),
        ];
    }

    /** @return array{bool, string, string} the core first, then by kind and name */
    private static function order(Component $component): array
    {
        return [$component->kind !== 'core', $component->kind, strtolower($component->name)];
    }

    /** "plugin" of "plugin:system:x:0". */
    private static function type(Component $component): string
    {
        return explode(':', $component->id)[0];
    }

    /** "x" of "component::com_x:1", of "module::mod_x:0" and of "package::pkg_x:0". */
    private static function nameKey(Component $component): string
    {
        return Names::key(explode(':', $component->id)[2] ?? '');
    }
}
