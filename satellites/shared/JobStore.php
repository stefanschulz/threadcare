<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/**
 * The jobs of a site, a file each, in PHP files that show nothing when they are fetched over the web. A job id runs once,
 * and one job runs at a time.
 */
final class JobStore
{
    public const STARTED = 'started';
    /** This id was here before: it is only answered with what became of it. */
    public const KNOWN = 'known';
    public const BUSY = 'busy';
    /** Seconds after which a job without an end no longer keeps others from starting. It stays "running": nobody knows. */
    public const DEAD_AFTER = 3600;
    private const KEEP = 100;
    private const GUARD = "<?php exit;\n";

    /** @var string */
    private $directory;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /** Notes a new job, unless it may not start. Fails closed: what cannot be written counts as busy. */
    public function start(Job $job, int $now): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            return self::BUSY;
        }
        $lock = @fopen($this->directory . '/lock', 'c');
        if ($lock === false) {
            return self::BUSY;
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                return self::BUSY;
            }
            if (is_file($this->file($job->id))) {
                return self::KNOWN;
            }
            $files = glob($this->directory . '/job-*.php') ?: [];
            foreach ($files as $file) {
                $other = $this->read($file);
                if ($other !== null && $other->state === Job::RUNNING && $now - $other->started < self::DEAD_AFTER) {
                    return self::BUSY;
                }
            }
            // the oldest go
            usort($files, static function (string $a, string $b): int {
                return filemtime($a) <=> filemtime($b);
            });
            foreach (array_slice($files, 0, max(0, count($files) - self::KEEP + 1)) as $file) {
                @unlink($file);
            }
            $job->started = $now;

            return $this->save($job) ? self::STARTED : self::BUSY;
        } finally {
            fclose($lock);
        }
    }

    public function save(Job $job): bool
    {
        $text = self::GUARD . $job->toJson();
        // whole or not at all
        $temporary = $this->file($job->id) . '.new';
        if (@file_put_contents($temporary, $text, LOCK_EX) !== strlen($text)) {
            return false;
        }
        @chmod($temporary, 0600);

        return rename($temporary, $this->file($job->id));
    }

    public function find(string $id): ?Job
    {
        return Job::isId($id) ? $this->read($this->file($id)) : null;
    }

    private function file(string $id): string
    {
        return $this->directory . '/job-' . $id . '.php';
    }

    private function read(string $file): ?Job
    {
        $content = is_file($file) ? file_get_contents($file) : false;
        if ($content === false || strpos($content, self::GUARD) !== 0) {
            return null;
        }
        try {
            return Job::fromJson(substr($content, strlen(self::GUARD)));
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }
}
