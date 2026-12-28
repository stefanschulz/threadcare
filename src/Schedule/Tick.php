<?php

declare(strict_types=1);

namespace ThreadCare\Schedule;

use Closure;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Mail\Notifier;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Security\Ledger;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Site\SiteStore;
use ThreadCare\Release\Home;
use ThreadCare\Update\NewestRelease;
use ThreadCare\Update\PhpReleases;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\HeldBack;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\Watcher;

/**
 * What one call does, of the cron address or of `threadcare cron run`: updates by rule and going ones, then the sites that are
 * due, then what there is time for. The caller takes the lock ({@see Cron::alone()}).
 */
final class Tick
{
    /** @param Closure(int): StreamTransport $transport */
    public function __construct(private readonly string $data, private readonly Closure $transport)
    {
    }

    /** @return string one line, without the names of sites */
    public function run(int $budget): string
    {
        $store = new SiteStore($this->data);
        $activity = new ActivityLog($this->data . '/activity.log');
        $round = new Round($store, $this->transport, static fn (): float => microtime(true), $activity);
        $runs = new RunStore($this->data);
        $ledger = new Ledger($this->data, $store, Vulnerabilities::sources($this->data));
        $notifier = new Notifier($this->data, $store, Notifier::mailer(...), $runs, $ledger);
        // updates nobody is watching; a step may take longer than a reading
        $slow = ($this->transport)(max(30, $budget));
        $runner = new Runner($store, $runs, $slow, new SiteCheck($slow), new Backups($this->data, $slow), $activity);
        $watcher = new Watcher($store, $runs, $runner, new FailureMail($this->data, $runs, Notifier::mailer(...)));
        $autopilot = new Autopilot(
            $store,
            $runs,
            $runner,
            new TimingStore($this->data),
            $ledger,
            new PresenceAsker($store, ($this->transport)(PresenceAsker::TIMEOUT)),
            new HeldBack($store, $this->data, Notifier::mailer(...)),
            $activity,
        );

        $start = microtime(true);
        $ledger->update(time());
        $started = $autopilot->run(time());
        $steps = $watcher->run($budget, time());
        $result = $round->run(max(2, $budget - (int) (microtime(true) - $start)));
        $answer = "read {$result['done']}, left {$result['left']}" . ($started > 0 ? ", updates started $started" : '') . ($steps > 0 ? ", update steps $steps" : '');
        // the PHP releases, for the hints in the overview; it gives up after 5 seconds
        if ($budget - (microtime(true) - $start) >= $budget / 2) {
            (new PhpReleases($this->data))->refresh(time());
            // and the newest ThreadCare, where this one is updated from releases
            if (Home::isInstalled()) {
                (new NewestRelease($this->data))->refresh(time());
            }
        }
        // what was just read, before it is mailed
        $ledger->update(time());
        // mail only while there is time for it; otherwise a later call with less to read sends it
        $remaining = $budget - (microtime(true) - $start);
        if ($remaining >= $budget / 2) {
            $mail = $notifier->run(time(), $result['left'] === 0, max(2, (int) $remaining - 1));
            $answer .= $mail === null ? '' : ", mail $mail";
        }
        // the known vulnerabilities, with what is left; a first read goes on over many calls
        $remaining = $budget - (microtime(true) - $start);
        if ($remaining >= $budget / 2) {
            foreach ((new Vulnerabilities($this->data, Vulnerabilities::sources($this->data)))->refresh(time(), min(20.0, $remaining / 2)) as $event) {
                $activity->record($event['event'], '-', '', $event['data']);
            }
            $ledger->update(time());
        }

        return "$answer\n";
    }
}
