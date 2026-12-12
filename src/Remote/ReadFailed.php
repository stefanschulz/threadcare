<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use RuntimeException;
use ThreadCare\Site\SiteState;

/** A site could not be read: it is unreachable or refuses. */
final class ReadFailed extends RuntimeException
{
    public function __construct(public readonly SiteState $state, string $message)
    {
        parent::__construct($message);
    }
}
