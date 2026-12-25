<?php

declare(strict_types=1);

/** Reads a passphrase from the input, hidden where the terminal allows it; never a command line option. */
function passphrase(string $prompt): string
{
    $typed = stream_isatty(STDIN);
    $hide = $typed && PHP_OS_FAMILY !== 'Windows';
    if ($typed) {
        fwrite(STDERR, $prompt . ($hide ? ': ' : ' (it will be visible): '));
    }
    if ($hide) {
        shell_exec('stty -echo');
    }
    $line = rtrim((string) fgets(STDIN), "\r\n");
    if ($hide) {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }

    return $line;
}
