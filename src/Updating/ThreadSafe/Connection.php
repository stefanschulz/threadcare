<?php

declare(strict_types=1);

namespace ThreadCare\Updating\ThreadSafe;

use InvalidArgumentException;
use SensitiveParameter;

/** One pairing with a ThreadSafe: the client it made for ThreadCare, and the profiles that client may ask about. */
final readonly class Connection
{
    public const PREFIX = 'tsc1:';

    /** @param list<array{id: string, name: string, site: string}> $profiles as last read; "site" is an address or a path */
    public function __construct(
        public string $id,
        public string $url,
        public string $client,
        #[SensitiveParameter]
        public string $secret,
        public string $fingerprint,
        public array $profiles = [],
    ) {
    }

    /**
     * @param string $pairing what ThreadSafe showed when it made the client (its docs/API.md 1)
     * @throws InvalidArgumentException
     */
    public static function pair(string $id, #[SensitiveParameter] string $pairing): self
    {
        $pairing = trim($pairing);
        $json = str_starts_with($pairing, self::PREFIX) ? base64_decode(strtr(substr($pairing, strlen(self::PREFIX)), '-_', '+/'), true) : false;
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || ($data['v'] ?? null) !== 1) {
            throw new InvalidArgumentException('This is not a pairing string of the ThreadSafe API (it begins with "tsc1:").');
        }
        foreach (['url', 'client', 'secret', 'fp'] as $key) {
            if (!is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new InvalidArgumentException('The pairing string is not complete.');
            }
        }
        if (preg_match('#^https?://[^\s?\#]+$#D', $data['url']) !== 1) {
            throw new InvalidArgumentException('The pairing string holds no web address.');
        }

        return new self($id, rtrim($data['url'], '/') . '/', $data['client'], $data['secret'], $data['fp']);
    }

    /** @param list<array{id: string, name: string, site: string}> $profiles */
    public function withProfiles(array $profiles): self
    {
        return new self($this->id, $this->url, $this->client, $this->secret, $this->fingerprint, $profiles);
    }

    /** @return array{id: string, name: string, site: string}|null */
    public function profile(string $id): ?array
    {
        foreach ($this->profiles as $profile) {
            if ($profile['id'] === $id) {
                return $profile;
            }
        }

        return null;
    }
}
