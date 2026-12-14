<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

/** A call of an HTTP API, with headers of its own. */
interface ApiTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{int, string} status and body
     * @throws ReadFailed if nothing answers
     */
    public function call(string $method, string $url, array $headers, string $body = ''): array;
}
