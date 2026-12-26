<?php

declare(strict_types=1);

namespace ThreadCare\Updating\ThreadSafe;

use ThreadCare\Remote\ApiTransport;
use ThreadCare\Site\Site;
use ThreadCare\Updating\Backup;
use ThreadCare\Updating\BackupRefused;
use ThreadCare\Updating\BackupSource;

/** Backups of a profile of a ThreadSafe. A site is set to "threadsafe:<connection>/<profile>". */
final class ThreadSafeBackups implements BackupSource
{
    public const PREFIX = 'threadsafe:';
    /** Seconds a backup may be old to serve for an update (docs/PHASE2.md 8.1). */
    private const MAX_AGE = 3600;

    public function __construct(
        private readonly ConnectionStore $connections,
        private readonly ApiTransport $transport,
    ) {
    }

    public static function setting(string $connection, string $profile): string
    {
        return self::PREFIX . "$connection/$profile";
    }

    public function start(Site $site, string $requestId, string $reason): Backup
    {
        [$connection, $profile] = $this->target($site);

        return $this->backup($connection, (new Client($connection, $this->transport))->send('POST', 'api/request', [
            'profile' => $profile, 'requestId' => $requestId, 'reason' => mb_substr($reason, 0, 200), 'maxAge' => self::MAX_AGE,
        ]));
    }

    public function status(Site $site, string $handle): Backup
    {
        [$connection] = $this->target($site);

        return $this->backup($connection, (new Client($connection, $this->transport))->send('GET', 'api/status?job=' . rawurlencode($handle)));
    }

    public function hold(Site $site, string $name): string
    {
        [$connection, $profile] = $this->target($site);
        (new Client($connection, $this->transport))->send('POST', 'api/hold', ['profile' => $profile, 'backup' => $name]);

        return "ThreadSafe holds the backup $name until you tick this run off.";
    }

    public function release(Site $site, string $name): void
    {
        [$connection, $profile] = $this->target($site);
        (new Client($connection, $this->transport))->send('POST', 'api/release', ['profile' => $profile, 'backup' => $name]);
    }

    /** @return array{Connection, string} */
    private function target(Site $site): array
    {
        [$id, $profile] = explode('/', substr($site->backup, strlen(self::PREFIX)), 2) + [1 => ''];
        $connection = $this->connections->find($id);
        if ($connection === null || $profile === '') {
            throw new BackupRefused('The ThreadSafe connection of this site is gone; choose its backup source anew.');
        }

        return [$connection, $profile];
    }

    /** @param array<mixed> $job as ThreadSafe answers */
    private function backup(Connection $connection, array $job): Backup
    {
        $handle = is_string($job['job'] ?? null) ? $job['job'] : '';
        $state = $job['state'] ?? '';
        if ($state === 'failed') {
            $why = is_string($job['message'] ?? null) ? $job['message'] : 'no reason given';

            return new Backup(Backup::FAILED, "The backup failed: $why", $handle);
        }
        $backup = (array) ($job['backup'] ?? []);
        $name = is_string($backup['name'] ?? null) ? $backup['name'] : '';
        if ($state !== 'done' || $name === '') {
            $progress = is_string($job['progress'] ?? null) ? $job['progress'] : 'working';

            return new Backup($state === 'queued' ? Backup::QUEUED : Backup::RUNNING, "ThreadSafe backs up: $progress", $handle);
        }
        $time = is_string($backup['time'] ?? null) ? str_replace(['T', 'Z'], [' ', ' UTC'], $backup['time']) : '';
        $warnings = is_int($backup['warnings'] ?? null) ? $backup['warnings'] : 0;
        // "written and complete" is all that is known: an encrypted backup cannot be read back there
        $text = "Backup $name of $time: written and complete"
            . ($warnings > 0 ? ", with $warnings warning(s)" : '')
            . (($backup['encrypted'] ?? false) === true ? ', encrypted' : '')
            . '.' . (is_string($backup['page'] ?? null) ? ' ' . $connection->url . $backup['page'] : '');

        return new Backup(Backup::DONE, $text, $handle, $name);
    }
}
