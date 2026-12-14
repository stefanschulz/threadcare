<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

use DateTimeZone;

/** What holds for the whole installation: the time zone and the window of the sites that have none of their own. */
final readonly class Timing
{
    public function __construct(
        public string $zone = 'UTC',
        public Window $window = new Window(),
    ) {
    }

    public function zone(): DateTimeZone
    {
        return new DateTimeZone($this->zone);
    }

    /** The window that holds for a site with these rules. */
    public function windowFor(Rules $rules): Window
    {
        return $rules->window ?? $this->window;
    }

    public static function isZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }
}
