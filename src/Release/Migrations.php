<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use RuntimeException;
use ThreadCare\Core\Version;

/**
 * What brings `data/` from one format to the next. Runs at the first start of the release that needs it (docs/PHASE4.md 2.6),
 * because only that release has the code. There is no migration yet.
 */
final class Migrations
{
    /** @return array<int, callable(string): void> by the format they produce; each gets the data directory */
    public static function all(): array
    {
        return [];
    }

    /**
     * Brings the data to the format of this program. Nothing to do is the usual case and costs one read.
     *
     * @param array<int, callable(string): void>|null $migrations
     */
    public static function run(string $data, int $target = Version::DATA_FORMAT, ?array $migrations = null, string $program = Version::CURRENT): void
    {
        $file = $data . '/' . DataVersion::FILE;
        $stored = json_decode((string) @file_get_contents($file), true);
        if (!is_array($stored) || !is_int($stored['dataFormat'] ?? null)) {
            return;
        }
        if ($stored['dataFormat'] >= $target) {
            return;
        }
        $lock = @fopen($data . '/migrate.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            flock($lock, LOCK_EX);
            // another request may have been first
            $stored = json_decode((string) @file_get_contents($file), true);
            $format = is_array($stored) && is_int($stored['dataFormat'] ?? null) ? $stored['dataFormat'] : $target;
            $migrations ??= self::all();
            for ($next = $format + 1; $next <= $target; $next++) {
                $migration = $migrations[$next] ?? throw new RuntimeException("No migration to the data format $next.");
                $migration($data);
                self::write($file, $next, $program);
            }
        } finally {
            fclose($lock);
        }
    }

    private static function write(string $file, int $format, string $program): void
    {
        $temporary = $file . '.' . getmypid() . '.tmp';
        $text = json_encode(['dataFormat' => $format, 'program' => $program], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($temporary, $text) !== strlen($text) || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new RuntimeException("Cannot write $file.");
        }
    }
}
