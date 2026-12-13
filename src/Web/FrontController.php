<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Mail\Notifier;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\PhpReleases;

/** What public/index.php answers: the cron address, or a page of the web interface. */
final class FrontController
{
    public function __construct(private readonly string $data)
    {
    }

    public function handle(Request $request): Response
    {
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
        $notifier = new Notifier($this->data, $store, Notifier::mailer(...));
        $releases = new PhpReleases($this->data);

        // no names of sites: the answer may end up in the log of a cron service
        return Response::text($cron->alone(static function () use ($round, $notifier, $releases, $budget): string {
            $start = microtime(true);
            $result = $round->run($budget);
            $answer = "read {$result['done']}, left {$result['left']}";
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
