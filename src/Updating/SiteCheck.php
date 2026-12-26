<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Remote\Browser;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Site\Site;

/**
 * The check around an update (docs/CONCEPT.md 7): front page and login page, from outside. It finds a dead site, not a
 * broken form.
 */
final class SiteCheck
{
    private const REDIRECTS = 5;
    private const PHP_ERROR = '#(Fatal error|Parse error)(</b>)?: |on line <b>\d+</b>|critical error on this website|Error displaying the error page#';

    public function __construct(private readonly Browser $browser)
    {
    }

    /**
     * The status of both pages, and what is wrong with them.
     *
     * @param string $system "joomla" or "wordpress"
     * @param array<string, int> $before the status each page had before; empty for the check before
     * @return array{status: array<string, int>, problems: list<string>}
     */
    public function check(Site $site, string $system, array $before = []): array
    {
        $base = (string) preg_replace('#/(index\.php)?\?threadcare=1$#D', '', $site->url);
        $pages = ['front page' => "$base/", 'login page' => $base . ($system === 'wordpress' ? '/wp-login.php' : '/administrator/index.php')];
        $status = [];
        $problems = [];
        foreach ($pages as $page => $url) {
            try {
                [$code, $body] = $this->open($url);
            } catch (ReadFailed $e) {
                $status[$page] = 0;
                $problems[] = "The $page does not answer: {$e->getMessage()}";

                continue;
            }
            $status[$page] = $code;
            if (isset($before[$page]) ? $code !== $before[$page] : $code >= 500) {
                $problems[] = "The $page answers $code" . (isset($before[$page]) ? ", before it was {$before[$page]}." : '.');
            }
            if (preg_match(self::PHP_ERROR, $body) === 1) {
                $problems[] = "The $page shows a PHP error.";
            }
            // as sent, so that markup can be looked for, and as read: a correct page writes "&" as "&amp;"
            if ($page === 'front page' && $site->checkText !== '' && !str_contains($body, $site->checkText)
                && !str_contains(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $site->checkText)) {
                $problems[] = 'The front page does not show the text set for this site.';
            }
        }

        return ['status' => $status, 'problems' => $problems];
    }

    /**
     * Follows redirects on the same host only; one that leads elsewhere is the answer.
     *
     * @return array{int, string}
     * @throws ReadFailed
     */
    private function open(string $url): array
    {
        for ($i = 0; ; $i++) {
            [$status, $body, $location] = $this->browser->get($url);
            if ($status < 300 || $status >= 400 || $location === '' || $i >= self::REDIRECTS) {
                return [$status, $body];
            }
            $parts = parse_url($url);
            $root = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $next = str_starts_with($location, '/') ? $root . $location : $location;
            if (!str_starts_with($next, "$root/")) {
                return [$status, $body];
            }
            $url = $next;
        }
    }
}
