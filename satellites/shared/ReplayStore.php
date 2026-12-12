<?php

/* Part of ThreadCare, GPL-3.0-or-later. Adapted from ThreadSafe (Web\AgentReplayStore). PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

/** The nonces seen lately, in one file. It fails closed: whatever cannot be read or written counts as seen. */
final class ReplayStore
{
    /** A request is accepted within WINDOW before and after its time, so its nonce is kept a little longer than both. */
    private const KEEP = 2 * Signature::WINDOW + 10;
    private const MAX = 20000;

    /** @var string */
    private $file;

    public function __construct(string $file)
    {
        $this->file = $file;
    }

    /** True if the nonce is new and now noted. */
    public function remember(string $nonce, int $now): bool
    {
        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return false;
        }
        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            return false;
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            @chmod($this->file, 0600);
            $content = stream_get_contents($handle);
            if ($content === false) {
                return false;
            }
            $kept = [];
            foreach (explode("\n", $content) as $line) {
                $parts = explode(' ', $line);
                if (count($parts) !== 2 || (int) $parts[0] <= $now) {
                    continue;
                }
                if ($parts[1] === $nonce) {
                    return false;
                }
                $kept[] = $line;
            }
            $kept[] = ($now + self::KEEP) . ' ' . $nonce;
            $text = implode("\n", array_slice($kept, -self::MAX)) . "\n";

            return ftruncate($handle, 0) && rewind($handle) && fwrite($handle, $text) === strlen($text) && fflush($handle);
        } finally {
            fclose($handle);
        }
    }
}
