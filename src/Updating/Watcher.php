<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Site\SiteStore;

/** For the cron call: goes on with runs nobody is watching and with those the rules started, and sends the mails that are still due. */
final class Watcher
{
    /** Seconds without a step after which a run counts as not watched. */
    public const UNWATCHED = 120;

    public function __construct(
        private readonly SiteStore $sites,
        private readonly RunStore $runs,
        private readonly Runner $runner,
        private readonly FailureMail $mail,
    ) {
    }

    /**
     * @param int $budget seconds this call may take
     * @return int how many steps were made
     */
    public function run(int $budget, int $now): int
    {
        $start = time();
        $steps = 0;
        foreach ($this->sites->all() as $site) {
            foreach ($this->runs->of($site->id) as $run) {
                // nobody waits in front of a run the rules or a mass start began: it is not left to rest first
                $unwatched = $run->state === Run::RUNNING && ($run->unattended() || $now - $run->touched >= self::UNWATCHED);
                while ($unwatched && time() - $start < $budget / 2) {
                    $next = $this->runner->advance($site, $run->id, time());
                    if ($next === null) {
                        break;
                    }
                    $steps++;
                    $run = $next;
                    $unwatched = $run->state === Run::RUNNING;
                    if ($run->waitsForBackup()) {
                        sleep(2);
                    }
                }
                $this->mail->send($site, $run, 10);
            }
        }

        return $steps;
    }
}
