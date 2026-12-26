<?php

declare(strict_types=1);

namespace ThreadCare\Schedule;

use Closure;
use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/**
 * One call of the cron address, or "Read all": reads the sites that are due, one site per step, as long as there is time.
 * What is left over is done by the next call.
 */
final class Round
{
    /** Seconds after which a site is read again; less than Reading::STALE_AFTER. */
    public const EVERY = 12 * 3600;
    /** Seconds after which a site that could not be read is tried again. */
    public const RETRY = 3600;
    /** Seconds for which "Read all" takes a site as just read, so that pressing it again goes on with the others. */
    public const JUST_READ = 60;

    /**
     * @param Closure(int): Transport $transport makes a transport with this timeout in seconds
     * @param Closure(): float $clock
     */
    public function __construct(
        private readonly SiteStore $store,
        private readonly Closure $transport,
        private readonly Closure $clock,
        private readonly Activity $activity = new NullActivity(),
    ) {
    }

    /**
     * @param int $budget seconds this call may take
     * @param bool $all every site not read a moment ago, not only those due
     * @return array{done: int, left: int}
     */
    public function run(int $budget, bool $all = false): array
    {
        $start = ($this->clock)();
        $due = $this->due((int) $start, $all);
        $done = 0;
        foreach ($due as $site) {
            $now = ($this->clock)();
            $remaining = $budget - ($now - $start);
            // a further step only while there is still half of the time for it
            if ($done > 0 && $remaining < $budget / 2) {
                break;
            }
            if ($this->store->find($site->id) === null) {
                continue;
            }
            // noted before the attempt: a site at which the server kills this call must not be first again and again
            $last = $this->store->reading($site->id);
            $this->store->saveReading($site->id, new Reading((int) $now, $last->failure, $last->error, $last->readAt, $last->inventory));
            (new Checker($this->store, ($this->transport)(max(2, (int) $remaining - 1)), $this->activity))->check($site, (int) $now);
            $done++;
        }

        return ['done' => $done, 'left' => count($due) - $done];
    }

    /** @return list<Site> the longest waiting first */
    private function due(int $now, bool $all): array
    {
        $due = [];
        foreach ($this->store->all() as $site) {
            $reading = $this->store->reading($site->id);
            $wait = $all ? self::JUST_READ : ($reading->failure === null ? self::EVERY : self::RETRY);
            if ($reading->triedAt === null || $now - $reading->triedAt >= $wait) {
                $due[] = [$reading->triedAt ?? 0, $site];
            }
        }
        usort($due, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($due, 1);
    }
}
