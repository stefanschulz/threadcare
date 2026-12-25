<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use Closure;

/**
 * Gets the package of a release and its signature from GitHub. The addresses are made here, from the version; nothing that an
 * answer says is followed but the redirect of the download, and only over https. Whatever arrives is used only if the
 * signature fits the key that came with this ThreadCare.
 */
final class Fetch
{
    private const BASE = 'https://github.com/stefanschulz/threadcare/releases/download/';
    private const MOST = 32 * 1024 * 1024;

    /** @param (Closure(string): (string|false))|null $get */
    public function __construct(private readonly string $publicKey, private readonly ?Closure $get = null)
    {
    }

    /** Writes the verified package to $target and returns the SHA-256 of the bytes that were checked. */
    public function package(string $version, string $target): string
    {
        if (!Manifest::isVersion($version)) {
            throw new PackageException('That is not a version.');
        }
        $url = self::BASE . "v$version/threadcare-$version.zip";
        $signature = $this->get("$url.sig");
        $package = $this->get($url);
        if (!Signature::fits($package, $signature, $this->publicKey)) {
            throw new PackageException('The signature does not fit this package. It was not used; nothing was changed.');
        }
        if (file_put_contents($target, $package) !== strlen($package)) {
            throw new PackageException("Cannot write $target");
        }

        return hash('sha256', $package);
    }

    private function get(string $url): string
    {
        $answer = ($this->get ?? self::download(...))($url);
        if ($answer === false || $answer === '' || strlen($answer) >= self::MOST) {
            throw new PackageException('Could not download ' . basename($url) . ' from GitHub. Try again, or upload the package by hand.');
        }

        return $answer;
    }

    private static function download(string $url): string|false
    {
        // GitHub answers with a redirect to where the file is; follow it, but never away from https
        for ($hop = 0; $hop < 4 && str_starts_with($url, 'https://'); $hop++) {
            $context = stream_context_create(['http' => ['timeout' => 30, 'user_agent' => 'ThreadCare', 'follow_location' => 0, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $context, 0, self::MOST);
            // file_get_contents() sets this
            $headers = http_get_last_response_headers() ?? [];
            $status = preg_match('#^HTTP/\S+ (\d{3})#', $headers[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
            if ($status === 200) {
                return $body;
            }
            $next = preg_grep('/^location:/i', $headers) ?: [];
            if ($status < 300 || $status >= 400 || $next === []) {
                break;
            }
            $url = trim(substr((string) reset($next), 9));
        }

        return false;
    }
}
