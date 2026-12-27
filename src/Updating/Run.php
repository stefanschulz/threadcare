<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

/** The update of chosen components of one site (docs/PHASE2.md 3.4), and what became of it. */
final class Run
{
    public const RUNNING = 'running';
    public const DONE = 'done';
    /** Something went wrong after the site was touched: it stays blocked until a person ticks the run off. */
    public const FAILED = 'failed';
    /** Stopped before anything was changed. */
    public const REFUSED = 'refused';

    public string $state = self::RUNNING;
    /** started by the rules, not by a person */
    public bool $byRules = false;
    /** started together with the runs of other sites, from the page of all updates: carried on by the cron address */
    public bool $together = false;
    /** "check", "read", "backup", "update" or "close" */
    public string $step = 'check';
    public int $touched;
    public ?int $finished = null;
    public ?int $ticked = null;
    public string $backupHandle = '';
    public string $backup = '';
    /** to hold and release the backup */
    public string $backupName = '';
    /** calls to the source in a row that got no answer */
    public int $backupSilent = 0;
    /** when the first of those silent answers came */
    public ?int $backupSilentSince = null;
    /** When the backup was first asked for; null before, and in runs from before this was noted. */
    public ?int $backupAsked = null;
    /** When the source first said that it is making the backup, after it may have waited for its turn. */
    public ?int $backupBegan = null;
    public string $system = '';
    /** @var array<string, int> the status of the pages before the update */
    public array $pages = [];
    /** @var list<string> */
    public array $messages = [];
    /** "" for no mail, "due" or "sent" */
    public string $mail = '';

    /** @param list<Item> $items */
    public function __construct(
        public readonly string $id,
        public readonly string $site,
        public readonly string $source,
        public readonly int $created,
        public array $items,
    ) {
        $this->touched = $created;
    }

    public function blocks(): bool
    {
        return $this->state === self::RUNNING || ($this->state === self::FAILED && $this->ticked === null);
    }

    public function waitsForBackup(): bool
    {
        return $this->state === self::RUNNING && $this->step === 'backup' && $this->backup !== '';
    }

    /** The site gave no usable answer about the update going on: it is not asked again at once. */
    public function unanswered(): bool
    {
        return $this->state === self::RUNNING && array_any($this->items, static fn (Item $i): bool => $i->state === Item::RUNNING && $i->silent > 0);
    }

    /** Nobody is expected to watch it: the cron address moves it on without the pause meant for abandoned runs. */
    public function unattended(): bool
    {
        return $this->byRules || $this->together;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['items' => array_map('get_object_vars', $this->items)] + get_object_vars($this);
    }

    /** @param array<mixed> $data as {@see toArray()} made it */
    public static function fromArray(array $data): self
    {
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $row) {
            $row = (array) $row;
            $item = new Item(self::text($row, 'kind'), self::text($row, 'id'), self::text($row, 'from'), self::text($row, 'to'));
            $item->state = self::text($row, 'state');
            $item->name = self::text($row, 'name');
            $item->job = self::text($row, 'job');
            $item->started = self::number($row, 'started') ?? 0;
            $item->silent = self::number($row, 'silent') ?? 0;
            $item->silentSince = self::number($row, 'silentSince');
            $item->messages = self::texts($row['messages'] ?? []);
            $items[] = $item;
        }
        $run = new self(self::text($data, 'id'), self::text($data, 'site'), self::text($data, 'source'), self::number($data, 'created') ?? 0, $items);
        $run->state = self::text($data, 'state');
        $run->byRules = ($data['byRules'] ?? null) === true;
        $run->together = ($data['together'] ?? null) === true;
        $run->step = self::text($data, 'step');
        $run->touched = self::number($data, 'touched') ?? 0;
        $run->finished = self::number($data, 'finished');
        $run->ticked = self::number($data, 'ticked');
        $run->backupHandle = self::text($data, 'backupHandle');
        $run->backup = self::text($data, 'backup');
        $run->backupName = self::text($data, 'backupName');
        $run->backupSilent = self::number($data, 'backupSilent') ?? 0;
        $run->backupSilentSince = self::number($data, 'backupSilentSince');
        $run->backupAsked = self::number($data, 'backupAsked');
        $run->backupBegan = self::number($data, 'backupBegan');
        $run->system = self::text($data, 'system');
        foreach ((array) ($data['pages'] ?? []) as $page => $status) {
            $run->pages[(string) $page] = is_int($status) ? $status : 0;
        }
        $run->messages = self::texts($data['messages'] ?? []);
        $run->mail = self::text($data, 'mail');

        return $run;
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /** @param array<mixed> $data */
    private static function number(array $data, string $key): ?int
    {
        return is_int($data[$key] ?? null) ? $data[$key] : null;
    }

    /** @return list<string> */
    private static function texts(mixed $list): array
    {
        return array_values(array_filter((array) $list, 'is_string'));
    }
}
