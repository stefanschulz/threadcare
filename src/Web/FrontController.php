<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Core\Version;
use ThreadCare\Release\HealthCheck;
use ThreadCare\Mail\Notifier;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\PhpReleases;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\Watcher;

/** What public/index.php answers: the cron address, or a page of the web interface. */
final class FrontController
{
    public function __construct(private readonly string $data)
    {
    }

    public function handle(Request $request): Response
    {
        // an update asks here whether the release it switched to answers
        $health = $request->query('health');
        if ($health !== null) {
            return HealthCheck::accepts($this->data, $health, time())
                ? Response::text(HealthCheck::answer(Version::CURRENT) . "\n")->withHeader('Cache-Control: no-store')
                : Response::text("Not found.\n", 404);
        }
        $transport = static fn (int $timeout): StreamTransport => new StreamTransport($timeout);
        // the second form is for servers that do not rewrite addresses
        $secret = preg_match('#/cron/([^/]*)/?$#D', $request->path, $match) === 1 ? $match[1] : $request->query('cron');
        if ($secret === null) {
            return (new App($this->data, $transport))->handle($request);
        }
        $cron = new Cron($this->data);
        if (!$cron->accepts($secret)) {
            return Response::text("Not found.\n", 404);
        }
        ignore_user_abort(true);
        // 0 means no limit; a caller of the address still does not wait for ever
        $budget = min($request->maxExecutionTime > 0 ? $request->maxExecutionTime : 30, 50);
        $store = new SiteStore($this->data);
        $round = new Round($store, $transport, static fn (): float => microtime(true));
        $runs = new RunStore($this->data);
        $notifier = new Notifier($this->data, $store, Notifier::mailer(...), $runs);
        $releases = new PhpReleases($this->data);
        // updates nobody is watching; a step may take longer than a reading
        $slow = new StreamTransport(max(30, $budget));
        $runner = new Runner($store, $runs, $slow, new SiteCheck($slow), new Backups($this->data, $slow));
        $watcher = new Watcher($store, $runs, $runner, new FailureMail($this->data, $runs, Notifier::mailer(...)));
        $autopilot = new Autopilot($store, $runs, $runner, new TimingStore($this->data));

        // no names of sites: the answer may end up in the log of a cron service
        return Response::text($cron->alone(static function () use ($autopilot, $watcher, $round, $notifier, $releases, $budget): string {
            $start = microtime(true);
            $started = $autopilot->run(time());
            $steps = $watcher->run($budget, time());
            $result = $round->run(max(2, $budget - (int) (microtime(true) - $start)));
            $answer = "read {$result['done']}, left {$result['left']}" . ($started > 0 ? ", updates started $started" : '') . ($steps > 0 ? ", update steps $steps" : '');
            // the PHP releases, for the hints in the overview; it gives up after 5 seconds
            if ($budget - (microtime(true) - $start) >= $budget / 2) {
                $releases->refresh(time());
            }
            // mail only while there is time for it; otherwise a later call with less to read sends it
            $remaining = $budget - (microtime(true) - $start);
            if ($remaining >= $budget / 2) {
                $mail = $notifier->run(time(), $result['left'] === 0, max(2, (int) $remaining - 1));
                $answer .= $mail === null ? '' : ", mail $mail";
            }

            return "$answer\n";
        }))->withHeader('Cache-Control: no-store');
    }
}
