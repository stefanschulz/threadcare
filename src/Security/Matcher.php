<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;

/** Which known vulnerabilities concern what is installed. Nothing about the sites leaves ThreadCare for this. */
final class Matcher
{
    public function __construct(private readonly Vulnerabilities $vulnerabilities)
    {
    }

    /**
     * The sources are read once for all sites together.
     *
     * @param array<string, Inventory> $inventories by site
     * @return array<string, list<Affected>> by site
     */
    public function match(array $inventories): array
    {
        $wanted = [];
        foreach ($inventories as $inventory) {
            foreach ($inventory->components as $component) {
                foreach (Names::ofComponent($component, $inventory->system) as $key) {
                    $wanted[$inventory->system][$key] = true;
                }
            }
        }
        $index = [];
        foreach ($wanted as $system => $keys) {
            $concerns = static fn (Entry $entry): bool => array_any(Names::ofEntry($entry, $system), static fn (string $key): bool => isset($keys[$key]));
            foreach ($this->vulnerabilities->findings($system, $concerns) as $finding) {
                foreach ($finding->reports as ['entry' => $entry]) {
                    foreach (Names::ofEntry($entry, $system) as $key) {
                        $index[$system][$key][$finding->id] = $finding;
                    }
                }
            }
        }
        $affected = [];
        foreach ($inventories as $site => $inventory) {
            $affected[$site] = [];
            $leaders = self::leaders($inventory);
            foreach ($inventory->components as $component) {
                $found = [];
                foreach (Names::ofComponent($component, $inventory->system) as $key) {
                    $found += $index[$inventory->system][$key] ?? [];
                }
                $leader = $leaders[self::product($component, 'plugin', 'module') ?? ''] ?? [];
                foreach ($found as $finding) {
                    if (self::concerns($finding, $leader, $inventory->system)) {
                        continue;
                    }
                    $match = self::check($finding, $component, $inventory->system);
                    if ($match !== null) {
                        $affected[$site][] = $match;
                    }
                }
            }
            $affected[$site] = self::coreOnce($affected[$site]);
        }

        return $affected;
    }

    /**
     * A Joomla product often comes as a component with modules and plugins of its name, which carry numbers of their own
     * ("1.0" beside the component's "5.2.7"). What concerns the component, or the package, is judged by its version alone.
     *
     * @return array<string, list<string>> the keys they are looked for under, by product
     */
    private static function leaders(Inventory $inventory): array
    {
        $leaders = [];
        foreach ($inventory->system === 'joomla' ? $inventory->components : [] as $component) {
            $product = self::product($component, 'component', 'package');
            if ($product !== null) {
                $leaders[$product] = array_merge($leaders[$product] ?? [], Names::ofComponent($component, 'joomla'));
            }
        }

        return $leaders;
    }

    /** The product a Joomla extension of one of these types belongs to by its element: "com_x", "mod_x" and "x" are one. */
    private static function product(Component $component, string ...$types): ?string
    {
        [$type, , $element] = explode(':', $component->id) + [1 => '', 2 => ''];

        return in_array($type, $types, true) && $element !== '' ? Names::key($element) : null;
    }

    /** @param list<string> $keys */
    private static function concerns(Finding $finding, array $keys, string $system): bool
    {
        return $keys !== [] && array_any($finding->reports, static fn (array $report): bool => array_intersect(Names::ofEntry($report['entry'], $system), $keys) !== []);
    }

    /**
     * WordPress lists itself twice, with the update within the installed branch and with the newest release. A
     * vulnerability of it is one finding all the same, with the smallest update that ends it.
     *
     * @param list<Affected> $found
     * @return list<Affected>
     */
    private static function coreOnce(array $found): array
    {
        // one that ends it before one that does not, an update before none, then the smaller step
        $better = static fn (Affected $a, Affected $b): int => [$a->fixed, $a->component->offered !== null] <=> [$b->fixed, $b->component->offered !== null]
            ?: version_compare((string) $b->component->offered, (string) $a->component->offered);
        $kept = [];
        foreach ($found as $i => $match) {
            $key = $match->component->kind === 'core' ? "core {$match->finding->id}" : $i;
            if (!isset($kept[$key]) || $better($match, $kept[$key]) > 0) {
                $kept[$key] = $match;
            }
        }

        return array_values($kept);
    }

    /** Null if the installed version is not affected, by any report about this component. */
    private static function check(Finding $finding, Component $component, string $system): ?Affected
    {
        $keys = Names::ofComponent($component, $system);
        $ranges = [];
        foreach ($finding->reports as ['entry' => $entry]) {
            // themes and plugins often share a name
            if ($system === 'wordpress' && $entry->theme !== ($component->kind === 'theme')) {
                continue;
            }
            $bySlug = $entry->slug !== null && in_array("slug:$entry->slug", $keys, true);
            foreach ($entry->products as $product) {
                // one record can name several products with versions of their own
                $one = new Entry($entry->id, $entry->cve, [$product], null, 0, 0, '', '');
                if ($bySlug || array_intersect(Names::ofEntry($one, $system), $keys) !== []) {
                    $ranges[] = $product['versions'];
                }
            }
        }
        $in = array_map(static fn (string $range): ?bool => Range::contains($range, $component->installed), $ranges);
        if (array_filter($in, static fn (?bool $hit): bool => $hit !== false) === []) {
            return null;
        }
        $offered = $component->offered;
        $fixed = $offered !== null && array_all($ranges, static fn (string $range): bool => Range::contains($range, $offered) === false);

        return new Affected($finding, $component, in_array(true, $in, true), $fixed);
    }
}
