<?php

declare(strict_types=1);

namespace ThreadCare\Protocol;

/**
 * Addresses in the messages of a site can carry secrets: Joomla and many WordPress updaters put the download key or licence
 * into the address of a package, and name it when the download fails. Only the host of an address is passed on.
 */
final class Addresses
{
    public static function shorten(string $message): string
    {
        $short = preg_replace_callback(
            '~\b(https?://)(?:[^\s/?#"\'<>]*@)?([A-Za-z0-9.\-\[\]:]*[A-Za-z0-9\]])([/?#&;=][^\s"\'<>]*)?~i',
            static function (array $m): string {
                return $m[1] . $m[2] . (($m[3] ?? '') === '' || $m[3] === '/' ? '' : '/…');
            },
            $message
        );

        // a message that cannot be searched is not passed on as it is
        return $short === null ? '(a message that could not be read)' : $short;
    }
}
