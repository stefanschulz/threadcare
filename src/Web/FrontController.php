<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Remote\StreamTransport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Site\SiteStore;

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
        $round = new Round(new SiteStore($this->data), $transport, static fn (): float => microtime(true));

        // no names of sites: the answer may end up in the log of a cron service
        return Response::text($cron->alone(static function () use ($round, $budget): string {
            $result = $round->run($budget);

            return "read {$result['done']}, left {$result['left']}\n";
        }))->withHeader('Cache-Control: no-store');
    }
}
