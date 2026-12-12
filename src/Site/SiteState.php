<?php

declare(strict_types=1);

namespace ThreadCare\Site;

/** What ThreadCare knows of a site. Only a fresh one can be "up to date". */
enum SiteState: string
{
    case Fresh = 'fresh';
    case Stale = 'stale';
    case Unreachable = 'unreachable';
    case Refused = 'refused';
    case Never = 'never read';
}
