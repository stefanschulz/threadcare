<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use RuntimeException;

/** Which services are asked for vulnerabilities, kept in data/vulnerability-sources.json. */
final class SourceChoice
{
    public const SERVICES = ['euvd' => 'European Vulnerability Database (ENISA)', 'nvd' => 'National Vulnerability Database (NIST, USA)'];

    /** @return list<string> the European database while nothing is chosen */
    public static function load(string $data): array
    {
        $file = "$data/vulnerability-sources.json";
        $stored = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($stored) ? array_values(array_intersect(array_keys(self::SERVICES), $stored)) : ['euvd'];
    }

    /** @param list<string> $services */
    public static function save(string $data, array $services): void
    {
        if (!is_dir($data) && !mkdir($data, 0700, true) && !is_dir($data)) {
            throw new RuntimeException("Cannot create $data");
        }
        if (file_put_contents("$data/vulnerability-sources.json", json_encode(array_values(array_intersect(array_keys(self::SERVICES), $services)), JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new RuntimeException('Cannot keep the choice of sources');
        }
    }
}
