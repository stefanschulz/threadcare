<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Site\Site;

/** Backups as ThreadCare knows them (docs/CONCEPT.md 8), so that ThreadSafe is one source among possible others. */
interface BackupSource
{
    /** Asks for a backup and returns what to ask about it. */
    public function start(Site $site): string;

    /** "running", "done" or "failed". */
    public function status(Site $site, string $handle): string;

    /** Name, time, where to find it, how far it was checked. */
    public function describe(Site $site, string $handle): string;

    public function hold(Site $site, string $handle): void;

    public function release(Site $site, string $handle): void;
}
