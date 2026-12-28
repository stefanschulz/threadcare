<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use RuntimeException;
use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Verdict;
use ThreadCare\Security\Ledger;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/**
 * For the cron call: starts the runs the rules allow (docs/PHASE3.md 2). It only starts them; they are moved on like
 * every other run.
 */
final class Autopilot
{
    /** Seconds after a run by the rules before the next one of the same site: one a day. */
    public const PAUSE = 20 * 3600;

    public function __construct(
        private readonly SiteStore $sites,
        private readonly RunStore $runs,
        private readonly Runner $runner,
        private readonly TimingStore $timing,
        private readonly ?Ledger $ledger = null,
        private readonly ?PresenceAsker $presence = null,
        private readonly ?HeldBack $held = null,
        private readonly Activity $activity = new NullActivity(),
    ) {
    }

    /** @return int how many runs were started */
    public function run(int $now): int
    {
        $timing = $this->timing->load();
        $started = 0;
        foreach ($this->sites->all() as $site) {
            $rules = $this->sites->rules($site->id);
            $reading = $this->sites->reading($site->id);
            if (Planner::hold($site, $rules, $reading, $this->runs->blocking($site->id) !== null, $now) !== null
                || $reading->inventory === null
                || !$timing->windowFor($rules)->contains($now, $timing->zone())
                // also after a run that changed nothing: it would only start again with the next call
                || $this->ranLately($site, $now)) {
                continue;
            }
            $take = [];
            foreach (Planner::plan($reading->inventory, $rules, $this->sites->seen($site->id), $this->sites->refused($site->id), $now, $site, $this->ledger?->fixes($site->id) ?? []) as $planned) {
                $c = $planned->component;
                if ($planned->verdict === Verdict::Take && $c->offered !== null) {
                    $take[] = Planner::version($c->kind, $c->id, $c->offered);
                }
            }
            if ($take === []) {
                $this->held?->release($site);
                continue;
            }
            // asked only now, just before a run would start
            if ($this->atWork($site)) {
                if ($this->held?->note($site, (int) $timing->windowFor($rules)->opened($now, $timing->zone()))) {
                    $this->activity->record('run.held', '-', '', ['site' => $site->id, 'name' => $site->name]);
                }
                $this->held?->mail($site, 20);
                continue;
            }
            $this->held?->release($site);
            try {
                $this->runner->create($site, $take, $now, true);
                $started++;
            } catch (RuntimeException) {
                // someone else started a run a moment ago
            }
        }

        return $started;
    }

    /** A site that cannot say does not hold the run back: an old connector would stop all automatic updates. */
    private function atWork(Site $site): bool
    {
        try {
            return ($this->presence?->ask($site)->active ?? 0) > 0;
        } catch (ReadFailed) {
            return false;
        }
    }

    private function ranLately(Site $site, int $now): bool
    {
        foreach ($this->runs->of($site->id) as $run) {
            if ($run->byRules && $now - $run->created < self::PAUSE) {
                return true;
            }
        }

        return false;
    }
}
