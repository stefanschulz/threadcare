<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * The one list of checks of a host: what the installer, the update and `threadcare doctor` ask before they go on (docs/PHASE4.md
 * 2.4). Each says what it found and what to do. It works on a list of facts, so that every case can be tried without a host that
 * has it; {@see facts()} reads them from this PHP.
 *
 * @phpstan-type Facts array{php: string, extensions: list<string>, wrappers: list<string>, ini: array<string, string|false>, free: int|null, writable: array<string, bool>, existing: array<string, bool>}
 */
final class Preflight
{
    public const string PHP = '8.4.0';
    public const array EXTENSIONS = ['json', 'mbstring', 'openssl', 'zlib'];
    public const int FREE_MINIMUM = 52428800;

    /**
     * The facts of this PHP and these directories.
     *
     * @param string $home the home of the installation (or the checkout), where releases are made
     * @param string $data the data directory
     * @return Facts
     */
    public static function facts(string $home, string $data): array
    {
        $ini = [];
        foreach (['allow_url_fopen', 'max_execution_time', 'memory_limit', 'open_basedir', 'upload_max_filesize', 'post_max_size'] as $name) {
            $ini[$name] = ini_get($name);
        }
        // under open_basedir even a question about a path outside of it is a warning on the page, so such a path is not asked about
        $seen = static fn (string $path): bool => self::mayLook($path);
        $writable = static fn (string $path): bool => $seen($at = self::existing($path)) && is_writable($at);
        $free = $seen($at = self::existing($home)) ? @disk_free_space($at) : false;

        return [
            'php' => PHP_VERSION,
            'extensions' => array_map('strtolower', get_loaded_extensions()),
            'wrappers' => stream_get_wrappers(),
            'ini' => $ini,
            'free' => $free === false ? null : (int) $free,
            'writable' => [$home => $writable($home), $data => $writable($data)],
            'existing' => [$home => $seen($home) && is_dir($home), $data => $seen($data) && is_dir($data)],
        ];
    }

    /** The directory itself, or the nearest one above it that exists: where a missing one would be made. */
    private static function existing(string $path): string
    {
        while (self::mayLook($path) && !is_dir($path) && dirname($path) !== $path) {
            $path = dirname($path);
        }

        return $path;
    }

    /** Whether PHP may look at $path at all: always without open_basedir. */
    public static function mayLook(string $path, ?string $openBasedir = null): bool
    {
        $openBasedir ??= (string) ini_get('open_basedir');

        return $openBasedir === '' || self::within([$path], $openBasedir);
    }

    /**
     * @param Facts $facts
     * @return list<Check>
     */
    public static function run(array $facts, string $home, string $data): array
    {
        $checks = [];
        $ok = version_compare($facts['php'], self::PHP, '>=');
        $checks[] = new Check('PHP', $ok ? Check::OK : Check::FAILURE, $facts['php'], $ok ? '' : 'ThreadCare needs PHP ' . self::PHP . ' or newer. Ask the host for it, or choose another PHP version for this site.');

        foreach (self::EXTENSIONS as $extension) {
            $has = in_array($extension, $facts['extensions'], true);
            $checks[] = new Check("Extension $extension", $has ? Check::OK : Check::FAILURE, $has ? 'loaded' : 'missing', $has ? '' : "Switch the PHP extension $extension on for this site, or ask the host to.");
        }

        $fopen = self::flag($facts['ini']['allow_url_fopen'] ?? false);
        $https = in_array('https', $facts['wrappers'], true);
        $reach = $fopen && $https;
        $checks[] = new Check(
            'Reaching the sites',
            $reach ? Check::OK : Check::FAILURE,
            $reach ? 'allow_url_fopen is on and https streams exist' : (!$fopen ? 'allow_url_fopen is off' : 'no https streams (openssl is missing)'),
            $reach ? '' : 'ThreadCare reads the sites over HTTPS with PHP streams: switch allow_url_fopen on and make sure openssl is loaded.',
        );

        $checks[] = self::directory('Home', $home, $facts);
        $checks[] = self::directory('Data', $data, $facts);

        $base = (string) ($facts['ini']['open_basedir'] ?? '');
        if ($base !== '' && !self::within([$home, $data], $base)) {
            $checks[] = new Check('open_basedir', Check::FAILURE, $base, 'The home and the data directory must lie inside open_basedir, or PHP cannot write there.');
        } else {
            $checks[] = new Check('open_basedir', Check::OK, $base === '' ? 'not set' : $base);
        }

        $free = $facts['free'];
        if ($free === null) {
            $checks[] = new Check('Free space', Check::WARNING, 'unknown', 'PHP cannot tell how much room the home has. An update needs about 50 MB for a second release.');
        } else {
            $enough = $free >= self::FREE_MINIMUM;
            $checks[] = new Check('Free space', $enough ? Check::OK : Check::WARNING, self::megabytes($free), $enough ? '' : 'An update needs about 50 MB for a second release next to the first.');
        }

        $time = (int) ($facts['ini']['max_execution_time'] ?? 0);
        $checks[] = new Check(
            'Time per request',
            $time === 0 || $time >= 20 ? Check::OK : Check::WARNING,
            $time === 0 ? 'no limit' : "$time s",
            $time === 0 || $time >= 20 ? '' : 'Unpacking a release and reading sites take steps of up to 20 seconds; with less, the steps are shorter and slower, and may stop.',
        );

        $memory = self::bytes((string) ($facts['ini']['memory_limit'] ?? '-1'));
        $checks[] = new Check(
            'Memory',
            $memory === -1 || $memory >= 67108864 ? Check::OK : Check::WARNING,
            $memory === -1 ? 'no limit' : self::megabytes($memory),
            $memory === -1 || $memory >= 67108864 ? '' : 'At least 64 MB are recommended.',
        );

        $upload = min(self::bytes((string) ($facts['ini']['upload_max_filesize'] ?? '0')), self::bytes((string) ($facts['ini']['post_max_size'] ?? '0')));
        $checks[] = new Check(
            'Upload of a release',
            $upload >= 1048576 ? Check::OK : Check::WARNING,
            self::megabytes($upload),
            $upload >= 1048576 ? '' : 'A release is under 1 MB; with a smaller limit, put the file into the home by hand (FTP).',
        );

        return $checks;
    }

    /** @param list<Check> $checks */
    public static function ready(array $checks): bool
    {
        foreach ($checks as $check) {
            if ($check->failed()) {
                return false;
            }
        }

        return true;
    }

    /** @param Facts $facts */
    private static function directory(string $name, string $path, array $facts): Check
    {
        $writable = $facts['writable'][$path] ?? false;
        $exists = $facts['existing'][$path] ?? false;
        if ($writable) {
            return new Check($name, Check::OK, $path . ($exists ? '' : ' (made when needed)') . ', writable');
        }

        return new Check($name, Check::FAILURE, $path . ($exists ? ', not writable' : ' does not exist and cannot be made'), "PHP must be able to write in $path: give the user of the web server the right to, or choose another place.");
    }

    /** @param list<string> $paths */
    private static function within(array $paths, string $openBasedir): bool
    {
        $allowed = array_filter(explode(PATH_SEPARATOR, $openBasedir), static fn (string $p): bool => $p !== '');
        foreach ($paths as $path) {
            $inside = false;
            foreach ($allowed as $root) {
                $root = rtrim($root, '/\\');
                $inside = $inside || $path === $root || str_starts_with($path, $root . '/') || str_starts_with($path, $root . '\\');
            }
            if (!$inside) {
                return false;
            }
        }

        return true;
    }

    private static function flag(string|false $value): bool
    {
        return $value !== false && in_array(strtolower($value), ['1', 'on', 'true', 'yes'], true);
    }

    /** The bytes of a size as php.ini writes it (`128M`, `2G`, `-1`). */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private static function megabytes(int $bytes): string
    {
        return round($bytes / 1048576, 1) . ' MB';
    }
}
