<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use Closure;

/**
 * Asks whether the release the pointer names answers: over the web at ThreadCare's own address, with a token that works for two
 * minutes, or on the command line through the launcher of the home.
 */
final class HealthCheck
{
    public const string FILE = 'update-health.json';

    public static function answer(string $version): string
    {
        return "ThreadCare $version";
    }

    /** True if the token is the one a check is waiting for. */
    public static function accepts(string $data, string $token, int $now): bool
    {
        $stored = json_decode((string) @file_get_contents($data . '/' . self::FILE), true);

        return is_array($stored) && is_string($stored['hash'] ?? null) && is_int($stored['until'] ?? null)
            && $stored['until'] >= $now && hash_equals($stored['hash'], hash('sha256', $token));
    }

    /**
     * @param string $address the address of the web interface
     * @param (Closure(string): ?string)|null $fetch
     * @return Closure(string): bool
     */
    public static function web(string $data, string $address, ?Closure $fetch = null): Closure
    {
        $fetch ??= static function (string $url): ?string {
            $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 15, 'follow_location' => 0]]));

            return $body === false ? null : $body;
        };

        return static function (string $version) use ($data, $address, $fetch): bool {
            $token = bin2hex(random_bytes(24));
            $file = $data . '/' . self::FILE;
            if (@file_put_contents($file, json_encode(['hash' => hash('sha256', $token), 'until' => time() + 120])) === false) {
                return false;
            }
            @chmod($file, 0600);
            try {
                $body = $fetch($address . '?health=' . $token);

                return $body !== null && trim($body) === self::answer($version);
            } finally {
                @unlink($file);
            }
        };
    }

    /** @return Closure(string): bool */
    public static function commandLine(string $home): Closure
    {
        return static function (string $version) use ($home): bool {
            if (!function_exists('proc_open')) {
                return false;
            }
            $process = proc_open([PHP_BINARY, $home . '/bin/threadcare', 'self-check'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if ($process === false) {
                return false;
            }
            $output = (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return proc_close($process) === 0 && trim($output) === self::answer($version);
        };
    }
}
