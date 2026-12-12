<?php

/* Part of ThreadCare, GPL-3.0-or-later. Adapted from ThreadSafe (Web\AgentPairing). PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/** The string that a connector shows and that is pasted into ThreadCare: its address and its secret. */
final class Pairing
{
    private const PREFIX = 'tc1:';

    public static function secret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Short, to be compared by eye on both sides. It does not give the secret away. */
    public static function fingerprint(string $secret): string
    {
        return implode('-', str_split(substr(hash('sha256', 'threadcare-fingerprint ' . $secret), 0, 16), 4));
    }

    public static function encode(string $url, string $secret): string
    {
        self::check($url, $secret);

        return self::PREFIX . Base64Url::encode((string) json_encode(
            ['v' => 1, 'url' => $url, 'secret' => $secret, 'fp' => self::fingerprint($secret)],
            JSON_UNESCAPED_SLASHES
        ));
    }

    /**
     * @return array{url: string, secret: string, fingerprint: string}
     * @throws InvalidArgumentException
     */
    public static function decode(string $text): array
    {
        $text = trim($text);
        if (strncmp($text, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            throw new InvalidArgumentException('This is not a pairing string of ThreadCare.');
        }
        $json = Base64Url::decode(substr($text, strlen(self::PREFIX)));
        $data = $json === null ? null : json_decode($json, true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('The pairing string is damaged. Copy it again.');
        }
        if (($data['v'] ?? null) !== 1) {
            throw new InvalidArgumentException('The pairing string is of another version of the connector.');
        }
        $url = $data['url'] ?? null;
        $secret = $data['secret'] ?? null;
        $fingerprint = $data['fp'] ?? null;
        if (!is_string($url) || !is_string($secret) || !is_string($fingerprint)) {
            throw new InvalidArgumentException('The pairing string is damaged. Copy it again.');
        }
        self::check($url, $secret);
        if (!hash_equals(self::fingerprint($secret), $fingerprint)) {
            throw new InvalidArgumentException('The pairing string is damaged. Copy it again.');
        }

        return ['url' => $url, 'secret' => $secret, 'fingerprint' => $fingerprint];
    }

    private static function check(string $url, string $secret): void
    {
        $parts = parse_url($url);
        if (
            $parts === false
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('The address of the connector is not usable.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $secret) !== 1) {
            throw new InvalidArgumentException('The secret in the pairing string is not usable.');
        }
    }
}
