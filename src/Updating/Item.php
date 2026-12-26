<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

/** One component of a run. */
final class Item
{
    public const WAITING = 'waiting';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';
    /** Nothing was changed: not offered any more, not allowed, or the site refused. */
    public const SKIPPED = 'skipped';

    public string $state = self::WAITING;
    public string $name = '';
    /** the id of the job on the site */
    public string $job = '';
    public int $started = 0;
    /** how often in a row the site gave no usable answer */
    public int $silent = 0;
    /** when the first of those silent answers came */
    public ?int $silentSince = null;
    /** @var list<string> */
    public array $messages = [];

    public function __construct(
        public readonly string $kind,
        public readonly string $id,
        public readonly string $from,
        public readonly string $to,
    ) {
    }

    public function end(string $state, string $message = ''): void
    {
        $this->state = $state;
        if ($message !== '') {
            $this->messages[] = $message;
        }
    }
}
