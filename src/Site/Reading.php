<?php

declare(strict_types=1);

namespace ThreadCare\Site;

use ThreadCare\Protocol\Inventory;

/** The last attempt to read a site, and the last inventory that was read, which may be older. */
final readonly class Reading
{
    /** Seconds after which an inventory no longer counts as fresh. */
    public const STALE_AFTER = 36 * 3600;

    public function __construct(
        public ?int $triedAt = null,
        public ?SiteState $failure = null,
        public string $error = '',
        public ?int $readAt = null,
        public ?Inventory $inventory = null,
    ) {
    }

    public function state(int $now): SiteState
    {
        return match (true) {
            $this->failure !== null => $this->failure,
            $this->readAt === null || $this->inventory === null => SiteState::Never,
            $now - $this->readAt > self::STALE_AFTER => SiteState::Stale,
            default => SiteState::Fresh,
        };
    }
}
