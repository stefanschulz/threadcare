<?php

declare(strict_types=1);

/** Reads a passphrase from the input, not shown where it is typed; never a command line option. */
function passphrase(string $prompt): string
{
    if (!stream_isatty(STDIN)) {
        return rtrim((string) fgets(STDIN), "\r\n");
    }
    fwrite(STDERR, "$prompt: ");
    if (PHP_OS_FAMILY === 'Windows') {
        return passphraseOnWindows();
    }
    shell_exec('stty -echo');
    $line = rtrim((string) fgets(STDIN), "\r\n");
    shell_exec('stty echo');
    fwrite(STDERR, "\n");

    return $line;
}

/**
 * PHP cannot switch off the echo of a Windows console, so PowerShell reads there. It hands the passphrase back in base64,
 * so that no code page changes it. Where it cannot read, nothing is read at all rather than in sight.
 */
function passphraseOnWindows(): string
{
    $script = '$s = Read-Host -AsSecureString;'
        . ' $p = [Runtime.InteropServices.Marshal]::PtrToStringBSTR([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s));'
        . ' [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($p))';
    // started from PowerShell 7, its module path would keep Windows PowerShell from loading its own modules
    $environment = array_filter(getenv(), static fn (string $name): bool => strcasecmp($name, 'PSModulePath') !== 0, ARRAY_FILTER_USE_KEY);
    $process = proc_open(['powershell', '-NoProfile', '-Command', $script], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, $environment);
    $output = $process === false ? '' : (string) stream_get_contents($pipes[1]);
    $status = $process === false ? 1 : proc_close($process);
    $lines = preg_split('/\R/', trim($output)) ?: [''];
    $passphrase = base64_decode((string) end($lines), true);
    if ($status !== 0 || $passphrase === false) {
        fwrite(STDERR, "The passphrase cannot be read without showing it here. Run this in PowerShell or cmd.\n");
        exit(1);
    }

    return $passphrase;
}
