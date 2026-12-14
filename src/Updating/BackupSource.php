<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Remote\ReadFailed;
use ThreadCare\Site\Site;

/**
 * Backups as ThreadCare knows them (docs/CONCEPT.md 8), so that ThreadSafe is one source among possible others. Every call
 * may throw ReadFailed (nothing usable answers: ask again) or BackupRefused.
 */
interface BackupSource
{
    /**
     * Asks for a backup. The same $requestId asks for the same backup, so a call without an answer is repeated.
     *
     * @throws ReadFailed|BackupRefused
     */
    public function start(Site $site, string $requestId, string $reason): Backup;

    /** @throws ReadFailed|BackupRefused */
    public function status(Site $site, string $handle): Backup;

    /**
     * Keeps the backup from being deleted. Returns what to tell a person, '' for nothing.
     *
     * @throws ReadFailed|BackupRefused
     */
    public function hold(Site $site, string $name): string;

    /** @throws ReadFailed|BackupRefused */
    public function release(Site $site, string $name): void;
}
