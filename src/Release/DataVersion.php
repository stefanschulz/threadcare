<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use ThreadCare\Core\Version;

/**
 * `data/version.json`: the format of what is stored in `data/` and the program that wrote it. A program refuses data of a newer
 * format than it knows, so that an old release put back by hand cannot damage what a newer one has changed (docs/PHASE4.md 2.6).
 */
final class DataVersion
{
    public const string FILE = 'version.json';

    /** Why this program must not start with this data, or null when it may; a missing file is data of the format 1. */
    public static function problem(string $data): ?string
    {
        $text = @file_get_contents($data . '/' . self::FILE);
        if ($text === false) {
            return null;
        }
        $decoded = json_decode($text, true);
        $format = is_array($decoded) ? ($decoded['dataFormat'] ?? null) : null;
        if (!is_int($format) || $format < 1) {
            return 'data/' . self::FILE . ' cannot be read. Nothing was started so that nothing is damaged; delete the file if you know the data is of format ' . Version::DATA_FORMAT . '.';
        }
        if ($format > Version::DATA_FORMAT) {
            return "The data is of format $format, written by ThreadCare " . (is_string($decoded['program'] ?? null) ? $decoded['program'] : '(unknown)')
                . '; this is ThreadCare ' . Version::CURRENT . ', which knows format ' . Version::DATA_FORMAT . '. Nothing was started so that nothing is damaged: use the newer release.';
        }

        return null;
    }

    /** Writes the file when it is missing (a new installation, or data from before the file existed). Failing to write is not an error. */
    public static function stamp(string $data): void
    {
        $file = $data . '/' . self::FILE;
        if (is_file($file) || !is_dir($data) || !is_writable($data)) {
            return;
        }
        $temporary = $file . '.' . getmypid() . '.tmp';
        $text = json_encode(['dataFormat' => Version::DATA_FORMAT, 'program' => Version::CURRENT], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        if (@file_put_contents($temporary, $text) === strlen($text)) {
            @rename($temporary, $file);
        }
        @unlink($temporary);
    }

    /** What the entry points call: the reason to stop, or null after the file is there. */
    public static function guard(string $data): ?string
    {
        $problem = self::problem($data);
        if ($problem === null) {
            self::stamp($data);
            Migrations::run($data);
        }

        return $problem;
    }
}
