<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Site\Site;

/** The explicit choice to update without a backup. */
final class NoBackup implements BackupSource
{
    public const NAME = 'none';

    public function start(Site $site, string $requestId, string $reason): Backup
    {
        return new Backup(Backup::DONE, 'There is no backup: this site is set to be updated without one.');
    }

    public function status(Site $site, string $handle): Backup
    {
        return $this->start($site, '', '');
    }

    public function hold(Site $site, string $name): string
    {
        return '';
    }

    public function release(Site $site, string $name): void
    {
    }
}
