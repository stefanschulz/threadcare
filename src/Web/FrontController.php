<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Core\Version;
use ThreadCare\Release\HealthCheck;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Tick;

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
        // no names of sites: the answer may end up in the log of a cron service
        $work = new Tick($this->data, $transport);

        return Response::text($cron->alone(static fn (): string => $work->run($budget)))->withHeader('Cache-Control: no-store');
    }
}
