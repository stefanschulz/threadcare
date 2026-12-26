<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use RuntimeException;

/** The runs of the sites, a file each under data/runs/<site>/: the history. A lock per site keeps two drivers apart. */
final class RunStore
{
    private const NAME = '/^[a-z0-9][a-z0-9-]{0,62}$/Di';

    /** How many runs of a site are kept; what still needs somebody, or a mail, stays beyond them. */
    private const KEPT = 100;

    /** @var array<string, list<Run>> by site, read once for a request; whoever takes the lock of a site reads anew */
    private array $read = [];

    public function __construct(private readonly string $directory)
    {
    }

    public function save(Run $run): void
    {
        $file = $this->directory($run->site) . '/' . $run->id . '.json';
        $json = json_encode($run->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $temporary = $file . '.tmp';
        if (file_put_contents($temporary, $json) !== strlen($json) || !chmod($temporary, 0600) || !rename($temporary, $file)) {
            throw new RuntimeException("Cannot write $file.");
        }
        unset($this->read[$run->site]);
    }

    public function find(string $site, string $id): ?Run
    {
        if (preg_match(self::NAME, $id) !== 1) {
            return null;
        }
        $file = $this->directory($site) . '/' . $id . '.json';
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? Run::fromArray($data) : null;
    }

    /**
     * Asks a run to stop. A mark of its own, written without the lock: a step that is going holds the lock and saves
     * the run when it ends, over anything written into it meanwhile.
     */
    public function stop(string $site, string $id): void
    {
        if (preg_match(self::NAME, $id) === 1) {
            touch($this->directory($site) . "/$id.stop");
        }
    }

    public function stopRequested(string $site, string $id): bool
    {
        clearstatcache();

        return preg_match(self::NAME, $id) === 1 && is_file($this->directory($site) . "/$id.stop");
    }

    public function clearStop(string $site, string $id): void
    {
        if ($this->stopRequested($site, $id)) {
            unlink($this->directory($site) . "/$id.stop");
        }
    }

    /**
     * Does the work when it is this call's turn at the site: waits for whoever is at it. For a short change of a run
     * that somebody else may change too: load it, change it and save it inside the work. Not from inside alone() or
     * inTurn() of the same site, which would wait for itself.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function inTurn(string $site, callable $work): mixed
    {
        $lock = fopen($this->directory($site) . '/lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException("Cannot lock the runs of $site.");
        }
        try {
            unset($this->read[$site]);

            return $work();
        } finally {
            fclose($lock);
        }
    }

    /** Reads anew from here on: what a long call read at its beginning, others may have changed. */
    public function forget(): void
    {
        $this->read = [];
    }

    /** Removes the oldest runs of a site beyond the newest ones, none that still needs somebody or a mail. */
    public function prune(string $site): void
    {
        foreach (array_slice($this->of($site), self::KEPT) as $run) {
            if (!$run->blocks() && $run->mail !== 'due') {
                $this->clearStop($site, $run->id);
                @unlink($this->directory($site) . "/$run->id.json");
            }
        }
        unset($this->read[$site]);
    }

    /** @return list<Run> the newest first */
    public function of(string $site): array
    {
        return $this->read[$site] ??= $this->readAll($site);
    }

    /** @return list<Run> the newest first */
    private function readAll(string $site): array
    {
        $runs = [];
        foreach (glob($this->directory($site) . '/*.json') ?: [] as $file) {
            $run = $this->find($site, basename($file, '.json'));
            if ($run !== null) {
                $runs[] = $run;
            }
        }
        usort($runs, static fn (Run $a, Run $b): int => [$b->created, $b->id] <=> [$a->created, $a->id]);

        return $runs;
    }

    /** The run that keeps the site from being updated: one that runs, or a failed one nobody has ticked off. */
    public function blocking(string $site): ?Run
    {
        foreach ($this->of($site) as $run) {
            if ($run->blocks()) {
                return $run;
            }
        }

        return null;
    }

    /** The run of a site that is going. */
    public function running(string $site): ?Run
    {
        foreach ($this->of($site) as $run) {
            if ($run->state === Run::RUNNING) {
                return $run;
            }
        }

        return null;
    }

    /** Whether somebody is at a step of this site right now. */
    public function busy(string $site): bool
    {
        return $this->alone($site, static fn (): bool => true) === null;
    }

    /**
     * Does the work unless somebody else is at this site.
     *
     * @template T
     * @param callable(): T $work
     * @return T|null null if busy
     */
    public function alone(string $site, callable $work): mixed
    {
        $lock = fopen($this->directory($site) . '/lock', 'c');
        if ($lock === false) {
            return null;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return null;
            }
            unset($this->read[$site]);

            return $work();
        } finally {
            fclose($lock);
        }
    }

    private function directory(string $site): string
    {
        if (preg_match(self::NAME, $site) !== 1) {
            throw new RuntimeException('Not a site id.');
        }
        $directory = "$this->directory/runs/$site";
        // two processes may make it at once, the second is told that it exists
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot make $directory.");
        }

        return $directory;
    }
}
