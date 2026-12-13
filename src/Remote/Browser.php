<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

/** Fetches a page as a visitor would, without following redirects. */
interface Browser
{
    /**
     * @return array{int, string, string} status, body, and where a redirect points ('' for none)
     * @throws ReadFailed if nothing answers
     */
    public function get(string $url): array;
}
