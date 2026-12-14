<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use RuntimeException;

/** The source says no; its message is for a person. */
final class BackupRefused extends RuntimeException
{
    /** @param bool $wait whether asking again later may help */
    public function __construct(string $message, public readonly bool $wait = false)
    {
        parent::__construct($message);
    }
}
