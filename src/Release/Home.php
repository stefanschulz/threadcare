<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * The home of an installation (docs/PHASE4.md 2.2): `current.php`, the pointer, `releases/<version>/`, `data/`, `bin/threadcare`.
 * A new version is a new directory under `releases/` and a rewritten pointer, so that going back is writing the old one again.
 * The stub of the web interface and the launcher in `bin/` read the pointer without this class (they start before any
 * autoloader); what they read is what {@see pointer()} writes.
 */
final class Home
{
    public const string POINTER = 'current.php';

    /** The text of the pointer: a first line that ends the script (the file cannot be fetched as a page), then the data as JSON. */
    public static function pointer(string $release): string
    {
        self::assertVersion($release);

        return "<?php http_response_code(404); exit; ?>\n" . json_encode(['release' => $release], JSON_THROW_ON_ERROR) . "\n";
    }

    /** The release the pointer names, or null when there is no pointer or it is not one. */
    public static function active(string $home): ?string
    {
        $text = @file_get_contents($home . '/' . self::POINTER);
        $newline = $text === false ? false : strpos($text, "\n");
        if ($text === false || $newline === false) {
            return null;
        }
        $data = json_decode(substr($text, $newline + 1), true);
        $release = is_array($data) ? ($data['release'] ?? null) : null;

        return is_string($release) && Manifest::isVersion($release) ? $release : null;
    }

    /** Makes a release the active one. The pointer is replaced by rename(), also over a read-only one, never written in place. */
    public static function activate(string $home, string $release): void
    {
        $text = self::pointer($release);
        $temporary = $home . '/' . self::POINTER . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $text) !== strlen($text) || !@rename($temporary, $home . '/' . self::POINTER)) {
            @unlink($temporary);
            throw new PackageException('Cannot write the pointer in ' . $home);
        }
    }

    public static function releasePath(string $home, string $release): string
    {
        self::assertVersion($release);

        return $home . '/releases/' . $release;
    }

    /** The stub for the document root: the stub of the release with the path of the home written into it. */
    public static function stub(string $template, string $home): string
    {
        if (substr_count($template, "'@HOME@'") !== 1) {
            throw new PackageException('The stub has no place for the home.');
        }

        return str_replace("'@HOME@'", var_export($home, true), $template);
    }

    /** True while the program runs through a home (the stub or the launcher defined it), false from a clone. */
    public static function isInstalled(): bool
    {
        return defined('THREADCARE_HOME');
    }

    /** The directory with `data/` in it: the home of an installation, or the checkout it runs from. */
    public static function base(string $checkout): string
    {
        return self::isInstalled() ? (string) constant('THREADCARE_HOME') : $checkout;
    }

    /** The file the crontab line names: the launcher in the home, which survives an update, or `bin/threadcare` of the checkout. */
    public static function command(string $checkout): string
    {
        return self::base($checkout) . '/bin/threadcare';
    }

    private static function assertVersion(string $release): void
    {
        if (!Manifest::isVersion($release)) {
            throw new PackageException("Not a version: $release");
        }
    }
}
