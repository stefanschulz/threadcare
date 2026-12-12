<?php

/*
 * Part of ThreadCare, GPL-3.0-or-later. Adapted from ThreadSafe (Web\AgentSignature).
 * satellites/shared/ runs on the managed sites too: PHP 7.4 syntax only.
 */

declare(strict_types=1);

namespace ThreadCare\Protocol;

/** Signs and checks the requests of ThreadCare to a connector (docs/CONNECTOR.md). */
final class Signature
{
    /** Seconds by which the clocks of both sides may differ. */
    public const WINDOW = 120;

    public const HEADER_TIME = 'X-ThreadCare-Time';
    public const HEADER_NONCE = 'X-ThreadCare-Nonce';
    public const HEADER_SIGNATURE = 'X-ThreadCare-Signature';

    public static function sign(string $secret, string $method, string $uri, int $time, string $nonce, string $body): string
    {
        $canonical = implode("\n", ['TC1', strtoupper($method), $uri, (string) $time, $nonce, hash('sha256', $body)]);

        return Base64Url::encode(hash_hmac('sha256', $canonical, $secret, true));
    }

    /**
     * The headers of a request, as ThreadCare sends it.
     *
     * @return array<string, string>
     */
    public static function headers(string $secret, string $method, string $uri, string $body, ?int $time = null): array
    {
        $time = $time ?? time();
        $nonce = bin2hex(random_bytes(12));

        return [
            self::HEADER_TIME => (string) $time,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($secret, $method, $uri, $time, $nonce, $body),
        ];
    }

    /**
     * Null if the request is good, otherwise why not: "headers", "signature", "time" or "replay". The signature is checked
     * before the time, so that only somebody with the secret can learn about the clock of the site.
     */
    public static function verify(
        ReplayStore $replays,
        string $secret,
        string $method,
        string $uri,
        string $body,
        string $time,
        string $nonce,
        string $signature,
        int $now
    ): ?string {
        if (
            preg_match('/^\d{1,12}$/D', $time) !== 1
            || preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce) !== 1
            || strlen($signature) !== 43
        ) {
            return 'headers';
        }
        if (!hash_equals(self::sign($secret, $method, $uri, (int) $time, $nonce, $body), $signature)) {
            return 'signature';
        }
        if (abs($now - (int) $time) > self::WINDOW) {
            return 'time';
        }

        return $replays->remember($nonce, $now) ? null : 'replay';
    }
}
