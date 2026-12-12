<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

interface Transport
{
    /**
     * @param array<string, string> $headers
     * @return array{int, string} status and body
     * @throws ReadFailed if there is no answer
     */
    public function post(string $url, array $headers, string $body): array;
}
