<?php

declare(strict_types=1);

namespace ThreadCare\Update;

/**
 * The newest release of every supported PHP branch, as php.net lists them, for a hint next to the PHP of a site. ThreadCare
 * cannot update PHP, and nothing about the sites is sent along. Without the list there is no hint.
 */
final class PhpReleases
{
    private const URL = 'https://www.php.net/releases/active.php';
    private const AGE = 24 * 3600;
    private const RETRY = 3600;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Fetches the list once a day, after a failure once an hour.
     *
     * @param (callable(): (string|false))|null $fetch
     */
    public function refresh(int $now, ?callable $fetch = null): void
    {
        $stored = $this->stored();
        if ($now - $stored['readAt'] < self::AGE || $now - $stored['triedAt'] < self::RETRY) {
            return;
        }
        $answer = ($fetch ?? self::fetch(...))();
        $branches = is_string($answer) ? self::parse($answer) : [];
        $stored = $branches === []
            ? ['triedAt' => $now] + $stored
            : ['triedAt' => $now, 'readAt' => $now, 'branches' => $branches];
        file_put_contents($this->file(), json_encode($stored, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /**
     * What there is for this version: [newer version, "patch" | "minor" | "major"], or "old" as the kind if its branch is no
     * longer supported.
     *
     * @return list<array{string, string}>
     */
    public function offers(string $version): array
    {
        $branches = $this->stored()['branches'];
        if ($branches === [] || preg_match('/^(\d+)\.(\d+)\.\d+/', $version, $m) !== 1) {
            return [];
        }
        uksort($branches, 'strnatcmp');
        $branch = "$m[1].$m[2]";
        $newest = (string) array_key_last($branches);
        if (!isset($branches[$branch])) {
            return version_compare($branch, $newest, '<') ? [[$branches[$newest], 'old']] : [];
        }
        $offers = version_compare($branches[$branch], $m[0], '>') ? [[$branches[$branch], 'patch']] : [];
        if (version_compare($branch, $newest, '<')) {
            $offers[] = [$branches[$newest], (int) $newest > (int) $m[1] ? 'major' : 'minor'];
        }

        return $offers;
    }

    /** @return array<string, string> branch => newest version */
    private static function parse(string $json): array
    {
        $data = json_decode($json, true);
        $branches = [];
        foreach (is_array($data) ? $data : [] as $major) {
            foreach (is_array($major) ? $major : [] as $branch => $release) {
                $version = is_array($release) ? ($release['version'] ?? null) : null;
                if (is_string($version) && preg_match('/^\d+\.\d+$/D', (string) $branch) === 1 && preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1) {
                    $branches[(string) $branch] = $version;
                }
            }
        }

        return $branches;
    }

    private static function fetch(): string|false
    {
        $context = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'ThreadCare', 'follow_location' => 0]]);

        return @file_get_contents(self::URL, false, $context, 0, 100_000);
    }

    private function file(): string
    {
        return $this->directory . '/php-releases.json';
    }

    /** @return array{triedAt: int, readAt: int, branches: array<string, string>} */
    private function stored(): array
    {
        $json = is_file($this->file()) ? (string) file_get_contents($this->file()) : '';
        $data = json_decode($json, true);
        $data = is_array($data) ? $data : [];
        $branches = [];
        foreach (is_array($data['branches'] ?? null) ? $data['branches'] : [] as $branch => $version) {
            if (is_string($version)) {
                $branches[(string) $branch] = $version;
            }
        }

        return [
            'triedAt' => is_int($data['triedAt'] ?? null) ? $data['triedAt'] : 0,
            'readAt' => is_int($data['readAt'] ?? null) ? $data['readAt'] : 0,
            'branches' => $branches,
        ];
    }
}
