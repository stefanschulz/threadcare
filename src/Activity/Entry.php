<?php

declare(strict_types=1);

namespace ThreadCare\Activity;

/** One line of `data/activity.log`. */
final readonly class Entry
{
    public const string UPDATES = 'updates';
    public const string SITES = 'sites';
    public const string SYSTEM = 'system';
    public const string LOGIN = 'login';
    public const string THREADCARE = 'threadcare';

    /** The kinds the page can be narrowed to, with their names. */
    public const array KINDS = [
        self::UPDATES => 'Updates',
        self::SITES => 'Sites',
        self::SYSTEM => 'System',
        self::LOGIN => 'Login',
        self::THREADCARE => 'ThreadCare',
    ];

    /**
     * @param array<string, bool|int|float|string> $values what else the line says (never `site` and `name`)
     */
    public function __construct(
        public int $time,
        public string $event,
        public string $user,
        public string $address,
        public ?string $site,
        public ?string $name,
        public array $values,
    ) {
    }

    /** @param array<mixed> $line */
    public static function fromLine(array $line): ?self
    {
        $event = $line['event'] ?? null;
        $time = is_string($line['time'] ?? null) ? strtotime($line['time']) : false;
        if (!is_string($event) || $event === '' || $time === false) {
            return null;
        }
        $values = [];
        foreach ($line as $key => $value) {
            if (!in_array($key, ['time', 'event', 'user', 'address', 'site', 'name'], true) && is_scalar($value)) {
                $values[(string) $key] = $value;
            }
        }
        $site = $line['site'] ?? null;
        $name = $line['name'] ?? null;

        return new self(
            $time,
            $event,
            is_string($line['user'] ?? null) ? $line['user'] : '-',
            is_string($line['address'] ?? null) ? $line['address'] : '',
            is_string($site) && $site !== '' ? $site : null,
            is_string($name) && $name !== '' ? $name : null,
            $values,
        );
    }

    public function kind(): string
    {
        $group = strstr($this->event, '.', true) ?: $this->event;

        return match ($group) {
            'run', 'backup' => self::UPDATES,
            'read', 'site' => self::SITES,
            'login', 'logout', 'passkey', 'password', 'two-factor' => self::LOGIN,
            'self-update' => self::THREADCARE,
            default => self::SYSTEM,
        };
    }

    /** The id of the run an entry is about, if it is about one. */
    public function run(): ?string
    {
        $run = $this->values['run'] ?? null;

        return is_string($run) && $run !== '' ? $run : null;
    }
}
