<?php

declare(strict_types=1);

namespace ThreadCare\Schedule;

use ThreadCare\Protocol\SecretFile;

/** The cron address /cron/<secret> and what is kept about it. */
final class Cron
{
    public function __construct(private readonly string $directory)
    {
    }

    public function path(): string
    {
        return '/cron/' . $this->secret()->readOrCreate();
    }

    public function accepts(string $given): bool
    {
        $secret = $this->secret()->read();

        return $secret !== null && hash_equals($secret, $given);
    }

    /** When the address was called last; null for never. */
    public function lastCall(): ?int
    {
        clearstatcache();
        $time = is_file("$this->directory/cron.lock") ? filemtime("$this->directory/cron.lock") : false;

        return $time === false ? null : $time;
    }

    /**
     * Runs the work unless another call is at it.
     *
     * @param callable(): string $work
     */
    public function alone(callable $work): string
    {
        $last = $this->lastCall();
        $lock = fopen("$this->directory/cron.lock", 'c');
        if ($lock === false) {
            return "cannot lock\n";
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return "busy\n";
            }
            // how far apart the calls are, for the hint about windows
            if ($last !== null) {
                file_put_contents("$this->directory/cron-gap", (string) (time() - $last));
            }
            touch("$this->directory/cron.lock");

            return $work();
        } finally {
            fclose($lock);
        }
    }

    /** Seconds between the last two calls, or null before there were two. */
    public function gap(): ?int
    {
        $file = "$this->directory/cron-gap";

        return is_file($file) ? (int) file_get_contents($file) : null;
    }

    private function secret(): SecretFile
    {
        return new SecretFile("$this->directory/cron-secret.php");
    }
}
