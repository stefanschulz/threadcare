<?php

declare(strict_types=1);

namespace ThreadCare\Security;

/**
 * The affected versions as the sources word them: "1.0-6.4.8", "0 ≤2.9.4", "0 <3.7.2", "n/a ≤≤ 1.2", "1.0 & 2.0-2.3".
 */
final class Range
{
    private const VERSION = '\d+(?:\.\d+)*[0-9a-z.\-]*?';

    /** Whether the version is affected, or null where that cannot be told. */
    public static function contains(string $range, string $version): ?bool
    {
        if ($version === '') {
            return null;
        }
        $v = self::VERSION;
        $unsure = trim($range) === '';
        foreach (preg_split('/\s*[&,]\s*/', trim($range), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (preg_match("/^($v)\s*[-–]\s*($v)$/iu", $part, $m) === 1) {
                $hit = version_compare($version, $m[1], '>=') && version_compare($version, $m[2], '<=');
            } elseif (preg_match("/^(?:($v|n\/a|\*)\s*)?(≤|<=|<)\s*≤?\s*($v)$/iu", $part, $m) === 1) {
                $hit = version_compare($version, $m[3], $m[2] === '<' ? '<' : '<=')
                    && (preg_match('/^\d/', $m[1]) !== 1 || $m[1] === '0' || version_compare($version, $m[1], '>='));
            } elseif (preg_match("/^($v)$/iu", $part, $m) === 1) {
                $hit = version_compare($version, $m[1], '==');
            } else {
                $unsure = true;
                continue;
            }
            if ($hit) {
                return true;
            }
        }

        return $unsure ? null : false;
    }
}
