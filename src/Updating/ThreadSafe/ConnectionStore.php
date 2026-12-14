<?php

declare(strict_types=1);

namespace ThreadCare\Updating\ThreadSafe;

use RuntimeException;

/** data/threadsafe/<id>.json, one per connection; the secret of the client is inside. */
final class ConnectionStore
{
    private const ID = '/^[a-z0-9][a-z0-9-]{0,62}$/D';

    public function __construct(private readonly string $data)
    {
    }

    public function freeId(string $name): string
    {
        $base = trim(substr((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), 0, 50), '-');
        $base = $base === '' ? 'threadsafe' : $base;
        $id = $base;
        for ($n = 2; $this->find($id) !== null; $n++) {
            $id = "$base-$n";
        }

        return $id;
    }

    public function save(Connection $connection): void
    {
        $directory = "$this->data/threadsafe";
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot make the directory for the ThreadSafe connections.');
        }
        $file = "$directory/$connection->id.json";
        $temporary = "$file." . bin2hex(random_bytes(4)) . '.tmp';
        // complete or not at all, and never readable by others
        if (@touch($temporary) && @chmod($temporary, 0600)
            && @file_put_contents($temporary, json_encode(get_object_vars($connection), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) !== false
            && @rename($temporary, $file)) {
            return;
        }
        @unlink($temporary);

        throw new RuntimeException('Cannot save the ThreadSafe connection.');
    }

    public function find(string $id): ?Connection
    {
        if (preg_match(self::ID, $id) !== 1 || !is_file("$this->data/threadsafe/$id.json")) {
            return null;
        }
        $data = json_decode((string) file_get_contents("$this->data/threadsafe/$id.json"), true);
        if (!is_array($data) || !is_string($data['url'] ?? null) || !is_string($data['client'] ?? null) || !is_string($data['secret'] ?? null)) {
            return null;
        }
        $profiles = [];
        foreach ((array) ($data['profiles'] ?? []) as $p) {
            if (is_array($p) && is_string($p['id'] ?? null)) {
                $profiles[] = ['id' => $p['id'], 'name' => (string) ($p['name'] ?? $p['id']), 'site' => (string) ($p['site'] ?? '')];
            }
        }

        return new Connection($id, $data['url'], $data['client'], $data['secret'], (string) ($data['fingerprint'] ?? ''), $profiles);
    }

    /** @return list<Connection> */
    public function all(): array
    {
        $connections = array_map(fn (string $file): ?Connection => $this->find(basename($file, '.json')), glob("$this->data/threadsafe/*.json") ?: []);

        return array_values(array_filter($connections));
    }

    public function remove(string $id): void
    {
        if ($this->find($id) !== null) {
            unlink("$this->data/threadsafe/$id.json");
        }
    }
}
