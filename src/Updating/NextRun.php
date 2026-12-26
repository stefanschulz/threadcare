<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Timing;
use ThreadCare\Rules\Verdict;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/** When the rules next start a run on a site, or why they do not: for the schedule and the overview. It changes nothing. */
final readonly class NextRun
{
    /**
     * @param int|null $at $now while the window is open; null if no run is coming
     * @param string|null $hold why none may start on this site at all
     * @param int $pending updates the site offers
     * @param int $taken those of them the rules take, now or after their wait
     */
    public function __construct(public ?int $at, public ?string $hold, public int $pending, public int $taken)
    {
    }

    /**
     * @param list<Run> $runs those of the site
     * @param array<string, string> $fixes component id => the version that ends a known vulnerability
     */
    public static function of(Site $site, Rules $rules, SiteStore $sites, Timing $timing, array $runs, bool $blocked, int $now, array $fixes = []): self
    {
        $reading = $sites->reading($site->id);
        $hold = Planner::hold($site, $rules, $reading, $blocked, $now);
        // not before the day after the last run by the rules
        $free = $now;
        foreach ($runs as $run) {
            if ($run->byRules) {
                $free = max($free, $run->created + Autopilot::PAUSE);
            }
        }
        $pending = 0;
        $ready = 0;
        $taken = 0;
        $from = PHP_INT_MAX;
        foreach ($reading->inventory === null ? [] : Planner::plan($reading->inventory, $rules, $sites->seen($site->id), $sites->refused($site->id), $now, $site, $fixes) as $planned) {
            $pending++;
            if ($planned->verdict === Verdict::Take) {
                $ready++;
                $taken++;
            } elseif ($planned->verdict === Verdict::Young) {
                $taken++;
                $from = min($from, $planned->from ?? $now);
            }
        }
        // what is ready goes at the next window; if everything still waits, at the first window after the wait
        $at = $hold === null && $taken > 0 ? $timing->windowFor($rules)->next($ready > 0 ? $free : max($free, $from), $timing->zone()) : null;

        return new self($at, $hold, $pending, $taken);
    }
}
