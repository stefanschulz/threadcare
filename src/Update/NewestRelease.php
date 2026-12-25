<?php

declare(strict_types=1);

namespace ThreadCare\Update;

use ThreadCare\Release\Manifest;

/**
 * The newest release of ThreadCare itself, as GitHub names it, for a hint in the web interface. The question carries nothing
 * about this installation. Without an answer there is no hint.
 */
final class NewestRelease
{
    private const URL = 'https://api.github.com/repos/stefanschulz/threadcare/releases/latest';
    private const AGE = 24 * 3600;
    private const RETRY = 3600;

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Asks once a day, after a failure once an hour.
     *
     * @param (callable(): (string|false))|null $fetch
     */
    public function refresh(int $now, ?callable $fetch = null): void
    {
        $stored = $this->stored();
        if ($now - $stored['readAt'] < self::AGE || $now - $stored['triedAt'] < self::RETRY) {
            return;
        }
        $this->ask($now, $fetch);
    }

    /**
     * Asks now, whenever that was done last. False if there was no usable answer.
     *
     * @param (callable(): (string|false))|null $fetch
     */
    public function ask(int $now, ?callable $fetch = null): bool
    {
        $stored = $this->stored();
        $answer = ($fetch ?? self::fetch(...))();
        $version = is_string($answer) ? self::parse($answer) : null;
        $stored = $version === null
            ? ['triedAt' => $now] + $stored
            : ['triedAt' => $now, 'readAt' => $now, 'version' => $version];
        file_put_contents($this->file(), json_encode($stored, JSON_THROW_ON_ERROR), LOCK_EX);

        return $version !== null;
    }

    /** When GitHub last answered, or null if it never did. */
    public function askedAt(): ?int
    {
        return $this->stored()['readAt'] ?: null;
    }

    /** The newest release if it is newer than the version given, or null. */
    public function newer(string $current): ?string
    {
        $version = $this->stored()['version'];

        return $version !== '' && version_compare($version, $current, '>') ? $version : null;
    }

    /** "1.3.0" of the tag "v1.3.0"; the answer is not trusted for anything else. */
    private static function parse(string $json): ?string
    {
        $data = json_decode($json, true);
        $tag = is_array($data) ? ($data['tag_name'] ?? null) : null;
        $version = is_string($tag) && str_starts_with($tag, 'v') ? substr($tag, 1) : '';

        return Manifest::isVersion($version) ? $version : null;
    }

    private static function fetch(): string|false
    {
        $context = stream_context_create(['http' => ['timeout' => 5, 'user_agent' => 'ThreadCare', 'follow_location' => 0]]);

        return @file_get_contents(self::URL, false, $context, 0, 200_000);
    }

    private function file(): string
    {
        return $this->directory . '/threadcare-release.json';
    }

    /** @return array{triedAt: int, readAt: int, version: string} */
    private function stored(): array
    {
        $data = json_decode(is_file($this->file()) ? (string) file_get_contents($this->file()) : '', true);
        $data = is_array($data) ? $data : [];
        $version = $data['version'] ?? null;

        return [
            'triedAt' => is_int($data['triedAt'] ?? null) ? $data['triedAt'] : 0,
            'readAt' => is_int($data['readAt'] ?? null) ? $data['readAt'] : 0,
            'version' => is_string($version) && Manifest::isVersion($version) ? $version : '',
        ];
    }
}
