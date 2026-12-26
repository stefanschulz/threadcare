<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\UpdateKind;

/** Says for a reading what the rules take, what waits and why (docs/PHASE3.md 2). It changes nothing. */
final class Planner
{
    /** Why no run may start by itself on this site at all, or null (docs/PHASE3.md 2.3). */
    public static function hold(Site $site, Rules $rules, Reading $reading, bool $blocked, int $now): ?string
    {
        $allows = $reading->inventory?->allows;

        return match (true) {
            !$rules->on => 'Automatic updates are off.',
            $blocked => 'An update is running, or a failed one has not been ticked off.',
            $reading->state($now) !== SiteState::Fresh => 'The last reading is old or failed.',
            $site->backup === '' || $site->backup === 'none' => 'No backup source is set.',
            $allows === null => 'The connector is too old to update.',
            $allows === Allows::REPORT => 'The site allows no updates.',
            default => null,
        };
    }

    /**
     * @param array<string, int> $seen when a version was first offered, by {@see version()}
     * @param list<string> $refused versions the site refused, by {@see version()}
     * @param Site|null $site the site of the inventory, for what its address forbids
     * @param array<string, string> $fixes component id => the version that ends a known vulnerability
     * @return list<Planned> one for every pending update, in the order of the inventory
     */
    public static function plan(Inventory $inventory, Rules $rules, array $seen, array $refused, int $now, ?Site $site = null, array $fixes = []): array
    {
        $plan = [];
        foreach ($inventory->components as $c) {
            if ($c->offered === null) {
                continue;
            }
            $version = self::version($c->kind, $c->id, $c->offered);
            $verdict = self::verdict($inventory, $rules, $c, in_array($version, $refused, true));
            if ($verdict === Verdict::Take && $site?->exposesPassword($inventory->system, $c->kind) === true) {
                $verdict = Verdict::Exposed;
            }
            $from = null;
            // a version not seen before starts to wait now
            $urgent = $rules->securityNow && ($fixes[$c->id] ?? null) === $c->offered;
            if ($verdict === Verdict::Take && $rules->waitDays > 0 && !$urgent) {
                $due = ($seen[$version] ?? $now) + $rules->waitDays * 86400;
                if ($due > $now) {
                    [$verdict, $from] = [Verdict::Young, $due];
                }
            }
            $plan[] = new Planned($c, $verdict, $from);
        }

        return $plan;
    }

    /** The name of one offered version of a component. */
    public static function version(string $kind, string $id, string $offered): string
    {
        return "$kind $id $offered";
    }

    private static function verdict(Inventory $inventory, Rules $rules, Component $c, bool $refused): Verdict
    {
        $mode = $rules->components["$c->kind $c->id"] ?? null;
        $kind = Classifier::classify($inventory->system, $c);
        $byKind = match ($kind) {
            UpdateKind::Patch => null,
            UpdateKind::Minor => $rules->minor ? null : Verdict::Minor,
            UpdateKind::Major => Verdict::Major,
            UpdateKind::Unknown => Verdict::Unknown,
        };

        return match (true) {
            !$c->obtainable => Verdict::Unobtainable,
            !$rules->on => Verdict::Off,
            $mode === Mode::Never => Verdict::Never,
            $mode === Mode::ByHand => Verdict::ByHand,
            $mode === null && $byKind !== null => $byKind,
            !Allows::permits($inventory->allows ?? Allows::REPORT, $kind->value) => Verdict::Site,
            $refused => Verdict::Refused,
            default => Verdict::Take,
        };
    }
}
