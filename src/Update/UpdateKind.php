<?php

declare(strict_types=1);

namespace ThreadCare\Update;

/** How big a step an offered update is (docs/CONCEPT.md 6). */
enum UpdateKind: string
{
    case Patch = 'patch';
    case Minor = 'minor';
    case Major = 'major';
    case Unknown = 'unknown';
}
