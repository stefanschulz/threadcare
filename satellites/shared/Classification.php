<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

/**
 * How big a step an offered update is (docs/CONCEPT.md 6): patch, minor, major or unknown. The site asks this to hold its
 * own limit, ThreadCare to show it. What is not plainly a version is unknown.
 */
final class Classification
{
    public static function of(string $system, Component $component): string
    {
        if ($component->offered === null) {
            return 'unknown';
        }
        // a translation is renewed under the same version and changes texts only
        if ($component->kind === 'translation') {
            return 'patch';
        }
        $from = self::numbers($component->installed);
        $to = self::numbers($component->offered);
        if ($from === null || $to === null || version_compare($component->offered, $component->installed, '<=')) {
            return 'unknown';
        }
        // WordPress counts the second number of its core as a release of its own (6.8 to 6.9)
        $major = $system === 'wordpress' && $component->kind === 'core' ? 2 : 1;
        for ($i = 0; $i < 4; $i++) {
            if ($from[$i] !== $to[$i]) {
                if ($i < $major) {
                    return 'major';
                }

                return $i === 1 ? 'minor' : 'patch';
            }
        }

        return 'unknown';
    }

    /**
     * One to four numbers, padded to four. Null for anything else: suffixes, dates as versions.
     *
     * @return list<int>|null
     */
    private static function numbers(string $version): ?array
    {
        if (preg_match('/^v?(\d{1,3})(\.\d{1,9}){0,3}$/D', $version) !== 1) {
            return null;
        }

        return array_slice(array_pad(array_map('intval', explode('.', ltrim($version, 'v'))), 4, 0), 0, 4);
    }
}
