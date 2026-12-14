<?php

declare(strict_types=1);

namespace ThreadCare\Updating\ThreadSafe;

use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Site\SiteState;
use ThreadCare\Updating\BackupRefused;

/** The signed calls of ThreadSafe's API (its docs/API.md 2 and 3). */
final class Client
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ApiTransport $transport,
    ) {
    }

    /** @return list<array{id: string, name: string, site: string}> */
    public function profiles(): array
    {
        $profiles = [];
        foreach ((array) ($this->send('GET', 'api/profiles')['profiles'] ?? []) as $p) {
            if (is_array($p) && is_string($p['id'] ?? null)) {
                $profiles[] = ['id' => $p['id'], 'name' => (string) ($p['name'] ?? $p['id']), 'site' => (string) ($p['site'] ?? '')];
            }
        }

        return $profiles;
    }

    /**
     * @param array<string, string|int>|null $body
     * @return array<mixed>
     * @throws ReadFailed|BackupRefused
     */
    public function send(string $method, string $call, ?array $body = null): array
    {
        $url = $this->connection->url . $call;
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $content = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $signed = implode("\n", ['TS1', $method, $path, $time, $nonce, hash('sha256', $content)]);
        [$status, $answer] = $this->transport->call($method, $url, [
            'X-ThreadSafe-Client' => $this->connection->client,
            'X-ThreadSafe-Time' => $time,
            'X-ThreadSafe-Nonce' => $nonce,
            'X-ThreadSafe-Signature' => rtrim(strtr(base64_encode(hash_hmac('sha256', $signed, $this->connection->secret, true)), '+/', '-_'), '='),
        ] + ($body === null ? [] : ['Content-Type' => 'application/json']), $content);
        $data = json_decode($answer, true);
        if ($status === 200 && is_array($data) && ($data['api'] ?? null) === 1) {
            return $data;
        }
        $error = is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : '';
        if ($error !== '' && $error !== 'replay') {
            $message = is_string($data['message'] ?? null) ? $data['message'] : $error;

            throw new BackupRefused("ThreadSafe: $message", $error === 'open-request' || $error === 'too-soon');
        }
        if ($status === 404) {
            throw new BackupRefused('ThreadSafe does not answer this client: check that it still exists there and that the address is right.');
        }

        throw new ReadFailed(SiteState::Refused, "ThreadSafe answered with status $status.");
    }
}
