<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use Closure;
use RuntimeException;

/**
 * The known vulnerabilities ThreadCare keeps in data/vulnerabilities/. A source is read in full at first, over as many calls
 * as that takes, then only what changed, and in full again once a month: what a source has withdrawn is not among the
 * changes. What was fetched stays while a source does not answer. A source can know
 * tens of thousands, so its entries are a line each and are never all in memory.
 */
final class Vulnerabilities
{
    private const AGE = 6 * 3600;
    private const RETRY = 3600;
    /** in the middle of a read: the source now and then does not answer a page, and a first read has well over a hundred */
    private const RETRY_GOING = 300;
    /** how long a source does not answer before that is worth telling */
    private const DOWN = 86400;
    private const FULL_AGE = 30 * 86400;
    /** a full read that misses more than this share of what is kept is not believed, and removes nothing */
    private const MOST_GONE = 0.1;
    /** pages of one source in one call */
    private const PAGES = 10;

    /** @var Closure(): float */
    private readonly Closure $clock;
    /** @var Closure(float): void */
    private readonly Closure $sleep;
    /** @var array<class-string<Source>, float> when a service that wants a pause was asked last */
    private array $asked = [];

    /**
     * @param list<Source>              $sources
     * @param (Closure(): float)|null   $clock
     * @param (Closure(float): void)|null $sleep
     */
    public function __construct(private readonly string $directory, private readonly array $sources, ?Closure $clock = null, ?Closure $sleep = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1e6));
        };
    }

    /** @return list<Source> those of the services chosen for the instance with this data directory */
    public static function sources(string $data): array
    {
        $sources = [];
        foreach (SourceChoice::load($data) as $service) {
            array_push($sources, ...($service === 'nvd'
                ? [new NvdSource('Joomla', 'security@joomla.org', 'joomla'), new NvdSource('Wordfence', 'security@wordfence.com', 'wordpress')]
                : [new EuvdSource('Joomla', 'joomla'), new EuvdSource('Wordfence', 'wordpress')]));
        }

        return $sources;
    }

    /** When any source, chosen or not, was last read through; 0 if never. */
    public static function lastRead(string $data): int
    {
        $last = 0;
        foreach (glob("$data/vulnerabilities/*.json") ?: [] as $file) {
            $state = json_decode((string) file_get_contents($file), true);
            if (is_array($state) && is_int($state['readAt'] ?? null)) {
                $last = max($last, $state['readAt']);
            }
        }

        return $last;
    }

    /**
     * Asks the sources that are due, as long as there is time.
     *
     * @return list<array{event: string, data: array<string, string|int>}> what is worth a line in the activity: a source was
     *     read through, or has not answered for a day (told once)
     */
    public function refresh(int $now, float $seconds): array
    {
        $events = [];
        $end = ($this->clock)() + $seconds;
        $due = [];
        foreach ($this->sources as $source) {
            $state = $this->state($source);
            if ($now - $state['failedAt'] >= ($state['startedAt'] > 0 ? self::RETRY_GOING : self::RETRY) && ($state['startedAt'] > 0 || $now - $state['readAt'] >= self::AGE)) {
                $due[] = [$state['triedAt'], $source];
            }
        }
        // the one waiting longest first, so that a long first read does not hold up the others
        usort($due, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($due as [, $source]) {
            if (($this->clock)() >= $end) {
                break;
            }
            array_push($events, ...$this->read($source, $now, $end));
        }

        return $events;
    }

    /**
     * Where a source stands, for the page: when it was last read through, and how far a running full read is.
     *
     * @return array{name: string, readAt: int, full: bool, page: int, pages: int, down: int}
     */
    public function status(Source $source): array
    {
        $state = $this->state($source);

        return [
            'name' => $source->name(),
            'readAt' => $state['readAt'],
            'full' => $state['startedAt'] > 0 && $state['since'] === null,
            'page' => $state['page'],
            'pages' => $state['pages'],
            'down' => $state['failedAt'] > 0 ? $state['downSince'] : 0,
        ];
    }

    /** @return list<array{event: string, data: array<string, string|int>}> */
    private function read(Source $source, int $now, float $end): array
    {
        $events = [];
        $state = $this->state($source);
        $entries = [];
        if ($state['startedAt'] === 0) {
            // a day of overlap: the source filters by date, not by time
            $full = $state['readAt'] === 0 || $now - $state['fullAt'] >= self::FULL_AGE;
            $state = ['startedAt' => $now, 'since' => $full ? null : $state['readAt'] - 86400, 'page' => 0] + $state;
            $this->forgetSeen($source);
        }
        $full = $state['since'] === null;
        $seen = [];
        $keep = null;
        $state = ['triedAt' => $now] + $state;
        for ($n = 0; $n < self::PAGES && ($this->clock)() < $end; $n++) {
            if ($source->pause() > 0) {
                $wait = ($this->asked[$source::class] ?? -1e12) + $source->pause() - ($this->clock)();
                if ($wait > 0) {
                    if (($this->clock)() + $wait >= $end) {
                        break;
                    }
                    ($this->sleep)($wait);
                }
                $this->asked[$source::class] = ($this->clock)();
            }
            $page = $source->page($state['page'], $state['since']);
            if ($page === null) {
                $state = ['failedAt' => $now, 'downSince' => $state['downSince'] ?: $now] + $state;
                if (!$state['told'] && $now - $state['downSince'] >= self::DOWN) {
                    $state = ['told' => 1] + $state;
                    $events[] = ['event' => 'vulnerabilities.failed', 'data' => ['source' => $source->name()]];
                }
                break;
            }
            foreach ($page['entries'] as $entry) {
                $entries[$entry->id] = $entry;
                $seen[] = $entry->id;
            }
            $state = ['page' => $state['page'] + 1, 'failedAt' => 0, 'downSince' => 0, 'told' => 0, 'pages' => $page['pages'] ?? 0] + $state;
            if (!$page['more']) {
                if ($full) {
                    $keep = array_fill_keys([...$this->seen($source), ...$seen], true);
                    $state = ['fullAt' => $state['startedAt']] + $state;
                }
                $state = ['readAt' => $state['startedAt'], 'startedAt' => 0, 'since' => null, 'page' => 0] + $state;
                break;
            }
        }
        $removed = $this->write($source, $state, $entries, $keep);
        if ($full && $state['startedAt'] === 0) {
            $events[] = ['event' => 'vulnerabilities.read', 'data' => ['source' => $source->name(), 'entries' => iterator_count($this->lines($source)), 'removed' => $removed]];
        }
        if ($keep !== null) {
            $this->forgetSeen($source);
        } elseif ($full && $seen !== []) {
            // what a full read has come across, so that its end knows what is missing
            file_put_contents($this->file($source, 'seen'), implode("\n", $seen) . "\n", FILE_APPEND | LOCK_EX);
        }

        return $events;
    }

    /** @return list<string> */
    private function seen(Source $source): array
    {
        $file = $this->file($source, 'seen');

        return is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    }

    private function forgetSeen(Source $source): void
    {
        $file = $this->file($source, 'seen');
        if (is_file($file)) {
            unlink($file);
        }
    }

    /** Changes when what is kept changes. */
    public function stamp(): string
    {
        return implode(';', array_map(function (Source $source): string {
            $file = $this->file($source, 'jsonl');
            clearstatcache(false, $file);

            return $this->readAt($source) . ':' . (is_file($file) ? filesize($file) . '@' . filemtime($file) : '');
        }, $this->sources));
    }

    /** When the source was last read through, 0 if never. */
    public function readAt(Source $source): int
    {
        return $this->state($source)['readAt'];
    }

    /**
     * What all sources know about one system; reports with the same CVE id are one finding. Only the entries $wanted takes
     * are kept: all of them would need more memory than a web host gives.
     *
     * @param Closure(Entry): bool $wanted
     * @return list<Finding>
     */
    public function findings(string $system, Closure $wanted): array
    {
        $reports = [];
        foreach ($this->sources as $source) {
            if ($source->system() === $system) {
                foreach ($this->entries($source) as $entry) {
                    if ($wanted($entry)) {
                        $reports[$entry->cve ?? $entry->id][] = ['source' => $source->name(), 'entry' => $entry];
                    }
                }
            }
        }
        $findings = [];
        foreach ($reports as $id => $of) {
            $findings[] = new Finding((string) $id, $system, $of);
        }

        return $findings;
    }

    /** @return iterable<string, Entry> by the source's own id */
    private function entries(Source $source): iterable
    {
        foreach ($this->lines($source) as $line) {
            $entry = Entry::fromArray(json_decode($line, true));
            if ($entry !== null) {
                yield $entry->id => $entry;
            }
        }
    }

    /** @return iterable<string> */
    private function lines(Source $source): iterable
    {
        $file = $this->file($source, 'jsonl');
        $handle = is_file($file) ? fopen($file, 'r') : false;
        if ($handle === false) {
            return;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                yield $line;
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{readAt: int, fullAt: int, triedAt: int, failedAt: int, startedAt: int, since: int|null, page: int, pages: int, downSince: int, told: int} */
    private function state(Source $source): array
    {
        $file = $this->file($source, 'json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $int = static fn (string $key): int => is_array($data) && is_int($data[$key] ?? null) ? $data[$key] : 0;

        return [
            'readAt' => $int('readAt'),
            'fullAt' => $int('fullAt'),
            'triedAt' => $int('triedAt'),
            'failedAt' => $int('failedAt'),
            'startedAt' => $int('startedAt'),
            'since' => $int('since') ?: null,
            'page' => $int('page'),
            'pages' => $int('pages'),
            'downSince' => $int('downSince'),
            'told' => $int('told'),
        ];
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, Entry>     $new  replace what is kept under the same id
     * @param array<string, true>|null $keep after a full read: the ids the source still has
     * @return int how many were removed
     */
    private function write(Source $source, array $state, array $new, ?array $keep): int
    {
        $file = $this->file($source, 'jsonl');
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0o700, true) && !is_dir(dirname($file))) {
            throw new RuntimeException('Cannot create the directory of the vulnerabilities.');
        }
        $gone = 0;
        if ($keep !== null) {
            $kept = 0;
            foreach ($this->lines($source) as $line) {
                $kept++;
                $gone += preg_match('/^\{"id":"([^"]+)"/', $line, $m) === 1 && !isset($keep[$m[1]]) ? 1 : 0;
            }
            if ($gone === 0 || $gone > $kept * self::MOST_GONE) {
                $keep = null;
            }
        }
        if ($new !== [] || $keep !== null) {
            // replaced in one step, so that nobody reads half a file
            $out = fopen("$file.new", 'w') ?: throw new RuntimeException('Cannot write the vulnerabilities.');
            foreach ($this->lines($source) as $line) {
                // every line begins with its id
                if (preg_match('/^\{"id":"([^"]+)"/', $line, $m) === 1 && !isset($new[$m[1]]) && ($keep === null || isset($keep[$m[1]]))) {
                    fwrite($out, $line);
                }
            }
            foreach ($new as $entry) {
                fwrite($out, json_encode($entry->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
            fclose($out);
            rename("$file.new", $file);
        }
        file_put_contents($this->file($source, 'json'), json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);

        return $keep === null ? 0 : $gone;
    }

    private function file(Source $source, string $type): string
    {
        return "$this->directory/vulnerabilities/{$source->key()}.$type";
    }
}
