<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use RuntimeException;
use ThreadCare\Site\SiteStore;

/**
 * The findings that concern the sites, in data/security.json: since when, whether they are over, and what was said not to
 * apply. Matching is done again only when a reading or what a source gave has changed.
 */
final class Ledger
{
    /** how long a finding that is over is still listed */
    private const KEPT = 30 * 86400;

    /** @param list<Source> $sources */
    public function __construct(private readonly string $directory, private readonly SiteStore $sites, private readonly array $sources)
    {
    }

    /**
     * @return list<array{site: string, finding: string, component: string, name: string, installed: string, offered: string|null,
     *     versions: string, score: float|null, title: string, links: list<array{source: string, url: string}>, sure: bool,
     *     fixed: bool, first: int, published: int, gone: int|null, hidden: bool, told?: bool, toldFix?: bool}>
     */
    public function records(): array
    {
        /** @var list<array{site: string, finding: string, component: string, name: string, installed: string, offered: string|null, versions: string, score: float|null, title: string, links: list<array{source: string, url: string}>, sure: bool, fixed: bool, first: int, published: int, gone: int|null, hidden: bool, told?: bool, toldFix?: bool}> $records */
        $records = array_values(array_filter((array) ($this->stored()['records'] ?? []), is_array(...)));

        return $records;
    }

    /** @return array<string, int> by site: the vulnerabilities that are still there and not set aside */
    public function counts(): array
    {
        $found = [];
        foreach ($this->records() as $record) {
            if ($record['gone'] === null && !$record['hidden']) {
                $found[$record['site']][$record['finding']] = true;
            }
        }

        return array_map(count(...), $found);
    }

    /** False while a source has not been read through once: what is known is then not the whole of it. */
    public function complete(): bool
    {
        $vulnerabilities = new Vulnerabilities($this->directory, $this->sources);

        // of several sources for a system, one that was read through is enough
        return array_all($this->sources, fn (Source $one): bool => array_any($this->sources, static fn (Source $source): bool => $source->system() === $one->system() && $vulnerabilities->readAt($source) > 0));
    }

    /**
     * With no source chosen nothing is looked up, and what is known stays as it was.
     *
     * @return int|null then when the sources were last read, 0 if never; null while one is chosen
     */
    public function frozenAt(): ?int
    {
        return $this->sources === [] ? Vulnerabilities::lastRead($this->directory) : null;
    }

    /** @return array<string, string> for a site: component id => the offered version that ends a known vulnerability */
    public function fixes(string $site): array
    {
        $fixes = [];
        foreach ($this->records() as $record) {
            if ($record['site'] === $site && $record['fixed'] && $record['offered'] !== null && $record['gone'] === null && !$record['hidden']) {
                $fixes[$record['component']] = $record['offered'];
            }
        }

        return $fixes;
    }

    /**
     * Notes that these were mailed, with whether an update that ends them was there then.
     *
     * @param list<array{site: string, finding: string, component: string, fixed: bool}> $mailed
     */
    public function told(array $mailed): void
    {
        $keys = [];
        foreach ($mailed as $record) {
            $keys[self::key($record)] = $record['fixed'];
        }
        $this->change(function (array $stored) use ($keys): array {
            $records = [];
            foreach ($this->records() as $record) {
                $key = self::key($record);
                if (isset($keys[$key])) {
                    $record['told'] = true;
                    $record['toldFix'] = $keys[$key] || ($record['toldFix'] ?? false);
                }
                $records[] = $record;
            }

            return ['records' => $records] + $stored;
        });
    }

    /** Matches again if anything has changed since the last time. */
    public function update(int $now): void
    {
        $vulnerabilities = new Vulnerabilities($this->directory, $this->sources);
        $inventories = [];
        $read = [];
        foreach ($this->sites->all() as $site) {
            $reading = $this->sites->reading($site->id);
            $read[$site->id] = $reading->readAt;
            if ($reading->inventory !== null) {
                $inventories[$site->id] = $reading->inventory;
            }
        }
        $stamp = hash('sha256', (string) json_encode([$read, $vulnerabilities->stamp(), array_map(static fn (Source $source): string => $source->key(), $this->sources)]));
        if (($this->stored()['stamp'] ?? null) === $stamp) {
            return;
        }
        $affected = (new Matcher($vulnerabilities))->match($inventories);
        // while a newly chosen source is being read, what it does not show yet is not gone; with none chosen, nothing is
        $frozen = $this->sources === [];
        $complete = !$frozen && $this->complete();
        $this->change(function (array $stored) use ($affected, $inventories, $read, $stamp, $now, $complete, $frozen): array {
            $before = [];
            foreach ($this->records() as $record) {
                $key = self::key($record);
                // WordPress itself was kept as two findings before, one for each of its updates
                if (isset($before[$key])) {
                    $other = $before[$key];
                    $record = [
                        'first' => min($record['first'], $other['first']),
                        'hidden' => $record['hidden'] || $other['hidden'],
                        'told' => ($record['told'] ?? false) || ($other['told'] ?? false),
                        'toldFix' => ($record['toldFix'] ?? false) || ($other['toldFix'] ?? false),
                    ] + $record;
                }
                $before[$key] = $record;
            }
            $records = [];
            foreach ($affected as $site => $found) {
                foreach ($found as $match) {
                    $key = self::key(['site' => (string) $site, 'finding' => $match->finding->id, 'component' => $match->component->id]);
                    $records[$key] = self::record((string) $site, $match, $before[$key]['first'] ?? $now, $before[$key]['hidden'] ?? false)
                        + array_intersect_key($before[$key] ?? [], ['told' => true, 'toldFix' => true]);
                }
            }
            foreach ($before as $key => $record) {
                if (isset($records[$key]) || !array_key_exists($record['site'], $read)) {
                    // still there, or the site is removed
                    continue;
                }
                if ($complete && isset($inventories[$record['site']])) {
                    $record['gone'] ??= $now;
                }
                if ($record['gone'] === null || $frozen || $now - $record['gone'] < self::KEPT) {
                    $records[$key] = $record;
                }
            }

            return ['stamp' => $stamp, 'records' => array_values($records)] + $stored;
        });
    }

    /** What a finding is about: WordPress itself is one thing, whichever of its updates ends the vulnerability. */
    public static function product(string $component): string
    {
        return $component === 'wordpress-major' ? 'wordpress' : $component;
    }

    /** @param array{site: string, finding: string, component: string} $record */
    private static function key(array $record): string
    {
        return "{$record['site']}|{$record['finding']}|" . self::product($record['component']);
    }

    /** "Does not apply" for one finding on one site, or back again. */
    public function hide(string $site, string $finding, bool $hidden): void
    {
        $this->change(static function (array $stored) use ($site, $finding, $hidden): array {
            $records = [];
            foreach ((array) ($stored['records'] ?? []) as $record) {
                if (is_array($record) && ($record['site'] ?? null) === $site && ($record['finding'] ?? null) === $finding) {
                    $record['hidden'] = $hidden;
                }
                $records[] = $record;
            }

            return ['records' => $records] + $stored;
        });
    }

    /** @return array<string, mixed> */
    private static function record(string $site, Affected $match, int $first, bool $hidden): array
    {
        $entry = $match->finding->reports[0]['entry'];
        $keys = Names::ofComponent($match->component, $match->finding->system);
        $versions = [];
        foreach ($match->finding->reports as ['entry' => $report]) {
            foreach ($report->products as $product) {
                $one = new Entry($report->id, $report->cve, [$product], null, 0, 0, '', '', $report->slug);
                if (array_intersect(Names::ofEntry($one, $match->finding->system), $keys) !== []) {
                    $versions[] = $product['versions'];
                }
            }
        }

        return [
            'site' => $site,
            'finding' => $match->finding->id,
            'component' => $match->component->id,
            'name' => $match->component->id === 'wordpress-major' ? 'WordPress' : $match->component->name,
            'installed' => $match->component->installed,
            'offered' => $match->component->offered,
            'versions' => implode(', ', array_unique($versions)),
            'score' => $match->finding->score(),
            'title' => $entry->title,
            'links' => array_map(static fn (array $report): array => ['source' => $report['source'], 'url' => $report['entry']->url], $match->finding->reports),
            'sure' => $match->sure,
            'fixed' => $match->fixed,
            'first' => $first,
            'published' => $entry->published,
            'gone' => null,
            'hidden' => $hidden,
        ];
    }

    /** @return array<mixed> */
    private function stored(): array
    {
        $file = "$this->directory/security.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * The cron call and a click must not overwrite each other.
     *
     * @param callable(array<mixed>): array<mixed> $change
     */
    private function change(callable $change): void
    {
        $lock = fopen("$this->directory/security.lock", 'c') ?: throw new RuntimeException('Cannot write the findings.');
        try {
            flock($lock, LOCK_EX);
            $data = $change($this->stored());
            file_put_contents("$this->directory/security.json.new", json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            rename("$this->directory/security.json.new", "$this->directory/security.json");
        } finally {
            fclose($lock);
        }
    }
}
