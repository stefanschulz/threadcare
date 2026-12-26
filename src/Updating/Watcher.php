<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/** For the cron call: goes on with runs nobody is watching and with those the rules started, and sends the mails that are still due. */
final class Watcher
{
    /** Seconds without a step after which a run counts as not watched. */
    public const UNWATCHED = 120;
    /** Seconds before a run that waits for its backup is asked again. */
    private const PAUSE = 2;

    public function __construct(
        private readonly SiteStore $sites,
        private readonly RunStore $runs,
        private readonly Runner $runner,
        private readonly FailureMail $mail,
    ) {
    }

    /**
     * Runs take turns, one step each: one that waits for its backup does not keep the others from theirs.
     *
     * @param int $budget seconds this call may take
     * @return int how many steps were made
     */
    public function run(int $budget, int $now): int
    {
        $start = time();
        $steps = 0;
        /** @var list<array{Site, Run}> $open */
        $open = [];
        foreach ($this->sites->all() as $site) {
            foreach ($this->runs->of($site->id) as $run) {
                // nobody waits in front of a run the rules or a mass start began: it is not left to rest first
                if ($run->state === Run::RUNNING && ($run->unattended() || $now - $run->touched >= self::UNWATCHED)) {
                    $open[] = [$site, $run];
                } else {
                    $this->mail->send($site, $run, 10);
                }
            }
        }
        /** @var array<int, float> $notBefore when a run that waits is asked again */
        $notBefore = [];
        while ($open !== [] && time() - $start < $budget / 2) {
            foreach ($open as $key => [$site, $run]) {
                if (($notBefore[$key] ?? 0.0) > microtime(true) || time() - $start >= $budget / 2) {
                    continue;
                }
                $next = $this->runner->advance($site, $run->id, time());
                if ($next === null) {
                    // somebody else is at it
                    unset($open[$key]);
                    continue;
                }
                $steps++;
                if ($next->state !== Run::RUNNING) {
                    unset($open[$key]);
                    $this->mail->send($site, $next, 10);
                    continue;
                }
                $open[$key] = [$site, $next];
                $notBefore[$key] = $next->waitsForBackup() ? microtime(true) + self::PAUSE : 0.0;
            }
            // sleeps only while every run that is left waits
            $soonest = $open === [] ? 0.0 : min(array_map(static fn (int $key): float => $notBefore[$key] ?? 0.0, array_keys($open)));
            $pause = $soonest - microtime(true);
            if ($pause > 0 && time() - $start < $budget / 2) {
                usleep((int) ($pause * 1_000_000));
            }
        }

        return $steps;
    }
}
