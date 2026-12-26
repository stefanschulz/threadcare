<?php

declare(strict_types=1);

namespace ThreadCare\Update;

use ThreadCare\Protocol\Inventory;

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

    /** The connector as its system lists it among what is installed: kind and id. */
    private const array COMPONENTS = [
        'joomla' => ['extension', 'plugin:system:threadcare:0'],
        'wordpress' => ['plugin', 'threadcare-connector/threadcare-connector.php'],
    ];

    /**
     * The version of the connector a site has. Right after an update of the connector the site can still run its old
     * code for a while, from PHP's cache of compiled files, and name the old version; what the system lists as
     * installed is the new one already. The newer of the two is taken.
     */
    public static function installed(Inventory $inventory): string
    {
        $version = $inventory->connector;
        foreach ($inventory->components as $component) {
            if ([$component->kind, $component->id] === (self::COMPONENTS[$inventory->system] ?? null) && version_compare($component->installed, $version, '>')) {
                $version = $component->installed;
            }
        }

        return $version;
    }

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
