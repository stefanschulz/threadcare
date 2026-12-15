<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/** What one check of the {@see Preflight} found: ok, a warning (it goes on, but look), or a failure (it must not go on). */
final readonly class Check
{
    public const string OK = 'ok';
    public const string WARNING = 'warning';
    public const string FAILURE = 'failure';

    public function __construct(
        public string $name,
        public string $status,
        public string $found,
        public string $advice = '',
    ) {
    }

    public function failed(): bool
    {
        return $this->status === self::FAILURE;
    }
}
