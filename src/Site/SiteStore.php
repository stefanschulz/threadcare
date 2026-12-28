<?php

declare(strict_types=1);

namespace ThreadCare\Site;

use RuntimeException;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;

/** One file per site under data/sites (holds the secret), one per last reading under data/readings. */
final class SiteStore
{
    private const ID = '/^[a-z0-9][a-z0-9-]{0,62}$/D';

    public function __construct(private readonly string $directory)
    {
    }

    /** An id made from the name, not yet taken. What an earlier site of that id left behind is thrown away. */
    public function freeId(string $name): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $base = substr($base === '' ? 'site' : $base, 0, 50);
        $id = $base;
        for ($n = 2; is_file($this->file('sites', $id)); $n++) {
            $id = "$base-$n";
        }
        $this->remove($id);

        return $id;
    }

    public function save(Site $site): void
    {
        $this->write('sites', $site->id, ['name' => $site->name, 'url' => $site->url, 'secret' => $site->secret,
            'backup' => $site->backup, 'checkText' => $site->checkText]);
    }

    public function find(string $id): ?Site
    {
        $data = $this->read('sites', $id);
        if (!is_string($data['name'] ?? null) || !is_string($data['url'] ?? null) || !is_string($data['secret'] ?? null)) {
            return null;
        }

        return new Site(
            $id,
            $data['name'],
            $data['url'],
            $data['secret'],
            is_string($data['backup'] ?? null) ? $data['backup'] : '',
            is_string($data['checkText'] ?? null) ? $data['checkText'] : '',
        );
    }

    /** @return list<Site> ordered by id */
    public function all(): array
    {
        $sites = [];
        foreach (glob($this->directory . '/sites/*.json') ?: [] as $file) {
            $site = $this->find(basename($file, '.json'));
            if ($site !== null) {
                $sites[] = $site;
            }
        }

        return $sites;
    }

    /** Everything that is kept about a site, the history of its updates with it. */
    public function remove(string $id): void
    {
        foreach (['sites', 'readings', 'rules', 'sightings', 'held'] as $kind) {
            $file = $this->file($kind, $id);
            if (is_file($file)) {
                unlink($file);
            }
        }
        $history = "$this->directory/runs/$id";
        if (is_dir($history)) {
            foreach (array_diff(scandir($history) ?: [], ['.', '..']) as $name) {
                unlink("$history/$name");
            }
            rmdir($history);
        }
    }

    public function saveRules(string $id, Rules $rules): void
    {
        $this->write('rules', $id, $rules->toArray());
    }

    public function rules(string $id): Rules
    {
        return Rules::fromArray($this->read('rules', $id));
    }

    public function saveReading(string $id, Reading $reading): void
    {
        $this->write('readings', $id, [
            'triedAt' => $reading->triedAt,
            'failure' => $reading->failure?->value,
            'error' => $reading->error,
            'readAt' => $reading->readAt,
            'inventory' => $reading->inventory?->toJson(),
        ]);
        if ($reading->failure === null && $reading->inventory !== null && $reading->readAt !== null) {
            $this->sight($id, $reading->inventory, $reading->readAt);
        }
    }

    /** @return array{window: int, count: int, mailed: bool}|null for a site whose automatic updates wait */
    public function held(string $id): ?array
    {
        $data = $this->read('held', $id);

        return is_int($data['window'] ?? null) && is_int($data['count'] ?? null)
            ? ['window' => $data['window'], 'count' => $data['count'], 'mailed' => ($data['mailed'] ?? false) === true]
            : null;
    }

    /** @param array{window: int, count: int, mailed: bool}|null $held */
    public function saveHeld(string $id, ?array $held): void
    {
        if ($held !== null) {
            $this->write('held', $id, $held);
        } elseif (is_file($this->file('held', $id))) {
            unlink($this->file('held', $id));
        }
    }

    /** @return array<string, int> when each version that is offered now was first seen, by {@see Planner::version()} */
    public function seen(string $id): array
    {
        $seen = [];
        foreach ((array) ($this->read('sightings', $id)['seen'] ?? []) as $version => $time) {
            if (is_int($time)) {
                $seen[(string) $version] = $time;
            }
        }

        return $seen;
    }

    /** @return list<string> the versions the site could not install, by {@see Planner::version()} */
    public function refused(string $id): array
    {
        return array_values(array_filter((array) ($this->read('sightings', $id)['refused'] ?? []), 'is_string'));
    }

    public function refuse(string $id, string $version): void
    {
        $refused = array_values(array_unique([...$this->refused($id), $version]));
        $this->write('sightings', $id, ['seen' => $this->seen($id), 'refused' => $refused]);
    }

    /** What is not offered any more is forgotten, a refusal with it. */
    private function sight(string $id, Inventory $inventory, int $now): void
    {
        $known = $this->seen($id);
        $seen = [];
        foreach ($inventory->components as $c) {
            if ($c->offered !== null) {
                $version = Planner::version($c->kind, $c->id, $c->offered);
                $seen[$version] = $known[$version] ?? $now;
            }
        }
        $refused = array_values(array_filter($this->refused($id), static fn (string $v): bool => isset($seen[$v])));
        $this->write('sightings', $id, ['seen' => $seen, 'refused' => $refused]);
    }

    public function reading(string $id): Reading
    {
        $data = $this->read('readings', $id);
        if ($data === []) {
            return new Reading();
        }

        return new Reading(
            is_int($data['triedAt'] ?? null) ? $data['triedAt'] : null,
            is_string($data['failure'] ?? null) ? SiteState::tryFrom($data['failure']) : null,
            is_string($data['error'] ?? null) ? $data['error'] : '',
            is_int($data['readAt'] ?? null) ? $data['readAt'] : null,
            is_string($data['inventory'] ?? null) ? Inventory::fromJson($data['inventory']) : null,
        );
    }

    private function file(string $kind, string $id): string
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new RuntimeException('Not a site id.');
        }

        return "$this->directory/$kind/$id.json";
    }

    /** @return array<mixed> empty if there is no usable file */
    private function read(string $kind, string $id): array
    {
        if (preg_match(self::ID, $id) !== 1 || !is_file($this->file($kind, $id))) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->file($kind, $id)), true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    private function write(string $kind, string $id, array $data): void
    {
        $file = $this->file($kind, $id);
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot make $directory.");
        }
        // complete or not at all
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($temporary, '') === false || !chmod($temporary, 0600)
            || file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $file)
        ) {
            @unlink($temporary);

            throw new RuntimeException("Cannot write $file.");
        }
    }
}
