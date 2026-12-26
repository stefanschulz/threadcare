<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

/** Where a backup stands: what a source answers. */
final readonly class Backup
{
    /** Waits for its turn at the source. */
    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';

    /**
     * @param string $text what a person reads: the progress, or the backup and where to find it
     * @param string $handle what to ask the source about
     * @param string $name of the backup once it is done, to hold and release it
     */
    public function __construct(
        public string $state,
        public string $text,
        public string $handle = '',
        public string $name = '',
    ) {
    }
}
