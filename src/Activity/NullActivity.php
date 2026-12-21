<?php

declare(strict_types=1);

namespace ThreadCare\Activity;

/** For tests and for the places that have no log (yet). */
final class NullActivity implements Activity
{
    public function record(string $event, string $user = '-', string $address = '', array $context = []): void
    {
    }

    public function recordLimited(string $bucket, int $perHour, string $event, string $user = '-', string $address = '', array $context = []): void
    {
    }
}
