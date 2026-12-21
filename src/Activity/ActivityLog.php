<?php

declare(strict_types=1);

namespace ThreadCare\Activity;

use Closure;

/**
 * What ThreadCare did, one JSON object per line in `data/activity.log` (docs/PHASE6.md 3.2). The idea and the care are those of the audit log of
 * ThreadSafe: it never holds a secret (a key that sounds like one - password, key, token, hash, secret, cookie - is left out whatever the caller
 * passes, so a passkey is called `device`), values are short single-line texts, numbers or booleans, and the file is rotated at a size with two
 * older generations (`activity.log.1`, `.2`). A write that fails is dropped: the action that made the entry goes on.
 */
final class ActivityLog implements Activity
{
    public const int GENERATIONS = 2;

    private const string SECRET_KEYS = '/pass|secret|key|token|hash|cookie/i';

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param Closure(): int|null $clock for tests: the time in seconds
     */
    public function __construct(private readonly string $file, private readonly int $maxBytes = 2097152, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function record(string $event, string $user = '-', string $address = '', array $context = []): void
    {
        $entry = ['time' => gmdate('Y-m-d\TH:i:s\Z', ($this->clock)()), 'event' => self::text($event), 'user' => self::text($user, 40), 'address' => preg_replace('/[^0-9a-fA-F:.]/', '?', $address)];
        foreach ($context as $name => $value) {
            $name = (string) $name;
            if (preg_match(self::SECRET_KEYS, $name) === 1 || isset($entry[$name]) || !is_scalar($value)) {
                continue;
            }
            $entry[self::text($name, 40)] = is_string($value) ? self::text($value) : $value;
        }

        $directory = dirname($this->file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        $this->rotate();
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line !== false && @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX) !== false) {
            @chmod($this->file, 0600);
        }
    }

    public function recordLimited(string $bucket, int $perHour, string $event, string $user = '-', string $address = '', array $context = []): void
    {
        $directory = dirname($this->file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0700, true);
        }
        $path = $directory . '/activity-limits.json';
        $handle = @fopen($path, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            if ($handle !== false) {
                fclose($handle);
            }
            $this->record($event, $user, $address, $context);

            return;
        }
        $now = ($this->clock)();
        try {
            $state = json_decode((string) stream_get_contents($handle), true);
            $state = is_array($state) ? $state : [];
            $seen = $state[$bucket] ?? null;
            $since = is_array($seen) && is_int($seen['since'] ?? null) ? $seen['since'] : null;
            $count = is_array($seen) && is_int($seen['count'] ?? null) ? $seen['count'] : 0;
            if ($since === null || $now - $since >= 3600 || $now < $since) {
                if ($count > $perHour) {
                    $context['notWritten'] = $count - $perHour;
                }
                $since = $now;
                $count = 0;
            }
            ++$count;
            $state[$bucket] = ['since' => $since, 'count' => $count];
            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, (string) json_encode($state));
            fflush($handle);
            @chmod($path, 0600);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        if ($count <= $perHour) {
            $this->record($event, $user, $address, $context);
        } elseif ($count === $perHour + 1) {
            $this->record('activity.limited', '-', '', ['of' => $event, 'note' => "more than $perHour within an hour; further ones are counted and not written until the hour is over"]);
        }
    }

    /**
     * The newest entries, newest first, of one site and of one kind if they are given.
     *
     * @return list<Entry>
     */
    public function recent(int $count = 20, ?string $site = null, ?string $kind = null): array
    {
        $entries = [];
        for ($generation = 0; $generation <= self::GENERATIONS && count($entries) < $count; ++$generation) {
            $file = $generation === 0 ? $this->file : $this->file . '.' . $generation;
            $lines = is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
            foreach (array_reverse($lines === false ? [] : $lines) as $line) {
                $data = json_decode($line, true);
                $entry = is_array($data) ? Entry::fromLine($data) : null;
                if ($entry === null || ($site !== null && $entry->site !== $site) || ($kind !== null && $entry->kind() !== $kind)) {
                    continue;
                }
                $entries[] = $entry;
                if (count($entries) >= $count) {
                    break;
                }
            }
        }

        return $entries;
    }

    private function rotate(): void
    {
        clearstatcache(true, $this->file);
        if (!is_file($this->file) || (int) filesize($this->file) < $this->maxBytes) {
            return;
        }
        for ($generation = self::GENERATIONS; $generation >= 1; --$generation) {
            $from = $generation === 1 ? $this->file : $this->file . '.' . ($generation - 1);
            if (is_file($from)) {
                @rename($from, $this->file . '.' . $generation);
            }
        }
    }

    private static function text(string $value, int $limit = 200): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';

        // not mb_substr(): the extension is not guaranteed; the u flag keeps a multi-byte character whole
        return preg_match('/^.{0,' . $limit . '}/su', $value, $match) === 1 ? $match[0] : '';
    }
}
