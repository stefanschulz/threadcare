<?php

declare(strict_types=1);

namespace ThreadCare\Update;

/**
 * The versions of the connectors that come with this ThreadCare, read from their sources in satellites/, which every
 * release holds. A site with an older one is told so; nothing is installed there by ThreadCare.
 */
final class Connectors
{
    private const array SOURCES = [
        'joomla' => ['joomla/plg_system_threadcare/threadcare.xml', '#<version>([^<]+)</version>#'],
        'wordpress' => ['wordpress/threadcare-connector/threadcare-connector.php', '#^ \* Version: (\S+)#m'],
    ];

    /** The version for this system, or null if it cannot be told. */
    public static function latest(string $system): ?string
    {
        [$file, $pattern] = self::SOURCES[$system] ?? [null, null];
        $path = dirname(__DIR__, 2) . "/satellites/$file";
        if ($pattern === null || !is_file($path)) {
            return null;
        }

        return preg_match($pattern, (string) file_get_contents($path), $match) === 1 ? $match[1] : null;
    }

    /** The version to install over the one a site has, or null if that one is not older. */
    public static function newer(string $system, string $installed): ?string
    {
        $latest = self::latest($system);

        return $latest !== null && version_compare($installed, $latest, '<') ? $latest : null;
    }
}
