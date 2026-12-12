<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Core\Version;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Site\SiteStore;

/** What public/index.php answers. */
final class FrontController
{
    public function __construct(private readonly string $data)
    {
    }

    /**
     * @param array<mixed> $query
     * @return array{int, string} status and plain text
     */
    public function handle(string $uri, array $query, int $maxExecutionTime): array
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        // the second form is for servers that do not rewrite addresses
        $secret = preg_match('#/cron/([^/]*)/?$#D', $path, $match) === 1 ? $match[1] : ($query['cron'] ?? null);
        if ($secret === null) {
            return [200, 'ThreadCare ' . Version::CURRENT . ": the web interface is not built yet.\n"];
        }
        $cron = new Cron($this->data);
        if (!is_string($secret) || !$cron->accepts($secret)) {
            return [404, "Not found.\n"];
        }
        ignore_user_abort(true);
        // 0 means no limit; a caller of the address still does not wait for ever
        $budget = min($maxExecutionTime > 0 ? $maxExecutionTime : 30, 50);
        $round = new Round(
            new SiteStore($this->data),
            static fn (int $timeout): StreamTransport => new StreamTransport($timeout),
            static fn (): float => microtime(true),
        );

        // no names of sites: the answer may end up in the log of a cron service
        return [200, $cron->alone(static function () use ($round, $budget): string {
            $result = $round->run($budget);

            return "read {$result['done']}, left {$result['left']}\n";
        })];
    }
}
