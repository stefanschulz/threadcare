<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Site\Site;

/** The explicit choice to update without a backup. */
final class NoBackup implements BackupSource
{
    public const NAME = 'none';

    public function start(Site $site): string
    {
        return '';
    }

    public function status(Site $site, string $handle): string
    {
        return 'done';
    }

    public function describe(Site $site, string $handle): string
    {
        return 'There is no backup: this site is set to be updated without one.';
    }

    public function hold(Site $site, string $handle): void
    {
    }

    public function release(Site $site, string $handle): void
    {
    }
}
