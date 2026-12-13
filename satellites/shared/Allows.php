<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

/** What the administrator of a site lets ThreadCare do there. A site that says nothing allows the report only. */
final class Allows
{
    public const REPORT = 'report';
    public const SMALL = 'small';
    public const EVERYTHING = 'everything';
    public const ALL = [self::REPORT, self::SMALL, self::EVERYTHING];

    /** @param string $classification as {@see Classification::of()} says it */
    public static function permits(string $allows, string $classification): bool
    {
        if ($allows === self::EVERYTHING) {
            return true;
        }

        // what cannot be classified is not small
        return $allows === self::SMALL && ($classification === 'patch' || $classification === 'minor');
    }
}
