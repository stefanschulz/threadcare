<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Remote\ApiTransport;
use ThreadCare\Site\Site;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;

/** The source a site is set to. */
final class Backups implements BackupSource
{
    private readonly BackupSource $none;
    private readonly BackupSource $threadSafe;

    public function __construct(string $data, ApiTransport $transport)
    {
        $this->none = new NoBackup();
        $this->threadSafe = new ThreadSafeBackups(new ConnectionStore($data), $transport);
    }

    public function start(Site $site, string $requestId, string $reason): Backup
    {
        return $this->of($site)->start($site, $requestId, $reason);
    }

    public function status(Site $site, string $handle): Backup
    {
        return $this->of($site)->status($site, $handle);
    }

    public function hold(Site $site, string $name): string
    {
        return $this->of($site)->hold($site, $name);
    }

    public function release(Site $site, string $name): void
    {
        $this->of($site)->release($site, $name);
    }

    private function of(Site $site): BackupSource
    {
        if ($site->backup === NoBackup::NAME) {
            return $this->none;
        }
        if (str_starts_with($site->backup, ThreadSafeBackups::PREFIX)) {
            return $this->threadSafe;
        }

        throw new BackupRefused('The backup source of this site is not known.');
    }
}
