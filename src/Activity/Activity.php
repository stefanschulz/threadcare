<?php

declare(strict_types=1);

namespace ThreadCare\Activity;

/** Where an action says that it was done (docs/PHASE6.md 3.3). Never throws: the activity must not stop an action. */
interface Activity
{
    /**
     * @param array<string, mixed> $context `site` (id) and `name` (of the site then) where a site is meant, and a few more single values; a key that sounds like a secret is left out
     */
    public function record(string $event, string $user = '-', string $address = '', array $context = []): void;

    /**
     * An event that can come in any number (something a visitor can cause as often as it likes): the first `$perHour` of a bucket in an
     * hour are written, then one line that says so, and the rest of the hour is only counted.
     *
     * @param array<string, mixed> $context
     */
    public function recordLimited(string $bucket, int $perHour, string $event, string $user = '-', string $address = '', array $context = []): void;
}
