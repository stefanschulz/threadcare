<?php

declare(strict_types=1);

namespace ThreadCare\Update;

use ThreadCare\Protocol\Component;

/** Sorts an offered update into patch, minor, major or unknown. What is not plainly a version is unknown. */
final class Classifier
{
    public static function classify(string $system, Component $component): UpdateKind
    {
        if ($component->offered === null) {
            return UpdateKind::Unknown;
        }
        // a translation is renewed under the same version and changes texts only
        if ($component->kind === 'translation') {
            return UpdateKind::Patch;
        }
        $from = self::numbers($component->installed);
        $to = self::numbers($component->offered);
        if ($from === null || $to === null || version_compare($component->offered, $component->installed, '<=')) {
            return UpdateKind::Unknown;
        }
        // WordPress counts the second number of its core as a release of its own (6.8 to 6.9)
        $major = $system === 'wordpress' && $component->kind === 'core' ? 2 : 1;
        for ($i = 0; $i < 4; $i++) {
            if ($from[$i] !== $to[$i]) {
                return match (true) {
                    $i < $major => UpdateKind::Major,
                    $i === 1 => UpdateKind::Minor,
                    default => UpdateKind::Patch,
                };
            }
        }

        return UpdateKind::Unknown;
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
