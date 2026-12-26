<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use Closure;

/** The entries of one issuer in the European Vulnerability Database, run by ENISA. */
final class EuvdSource implements Source
{
    private const URL = 'https://euvdservices.enisa.europa.eu/api/search';
    private const SIZE = 100;

    /** @var Closure(string): (string|false) */
    private readonly Closure $fetch;

    /** @param (Closure(string): (string|false))|null $fetch */
    public function __construct(private readonly string $issuer, private readonly string $system, ?Closure $fetch = null)
    {
        $this->fetch = $fetch ?? self::fetch(...);
    }

    public function key(): string
    {
        return 'euvd-' . strtolower($this->issuer);
    }

    public function name(): string
    {
        return "EUVD (ENISA), from $this->issuer";
    }

    public function system(): string
    {
        return $this->system;
    }

    public function pause(): int
    {
        return 0;
    }

    public function page(int $page, ?int $since): ?array
    {
        $query = ['assigner' => $this->issuer, 'size' => self::SIZE, 'page' => $page] + ($since === null ? [] : ['fromUpdatedDate' => gmdate('Y-m-d', $since)]);
        $answer = ($this->fetch)(self::URL . '?' . http_build_query($query));
        $data = is_string($answer) ? json_decode($answer, true) : null;
        if (!is_array($data) || !is_array($data['items'] ?? null) || !is_int($data['total'] ?? null)) {
            return null;
        }
        $entries = [];
        foreach ($data['items'] as $item) {
            $entry = is_array($item) ? $this->entry($item) : null;
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return [
            'entries' => $entries,
            'more' => $data['items'] !== [] && ($page + 1) * self::SIZE < $data['total'],
            'pages' => (int) ceil($data['total'] / self::SIZE),
        ];
    }

    /** @param array<mixed> $item */
    private function entry(array $item): ?Entry
    {
        $id = $item['id'] ?? null;
        if (!is_string($id) || preg_match('/^EUVD-\d{4}-\d+$/D', $id) !== 1) {
            return null;
        }
        $products = [];
        foreach (is_array($item['enisaIdProduct'] ?? null) ? $item['enisaIdProduct'] : [] as $affected) {
            $name = $affected['product']['name'] ?? null;
            if (is_string($name) && $name !== '') {
                // some entries name the vendor beside the products instead of with each
                $vendor = $affected['product']['vendor']['name'] ?? $item['enisaIdVendor'][0]['vendor']['name'] ?? '';
                $versions = $affected['product_version'] ?? '';
                $products[] = ['vendor' => is_string($vendor) ? $vendor : '', 'name' => $name, 'versions' => is_string($versions) ? $versions : ''];
            }
        }
        $references = is_string($item['references'] ?? null) ? $item['references'] : '';
        $slug = $this->system === 'wordpress' ? self::slug($references) : null;
        $theme = $this->system === 'wordpress' && (preg_match('#themes\.trac\.wordpress\.org|wordpress\.org/themes/|/wordpress/theme/#', $references) === 1
            || preg_grep('/\btheme$/i', array_column($products, 'name')) !== []);
        $score = $item['baseScore'] ?? null;
        $description = is_string($item['description'] ?? null) ? $item['description'] : '';

        return new Entry(
            $id,
            preg_match('/CVE-\d{4}-\d+/', is_string($item['aliases'] ?? null) ? $item['aliases'] : '', $m) === 1 ? $m[0] : null,
            $products,
            (is_int($score) || is_float($score)) && $score >= 0 ? (float) $score : null,
            self::time($item['datePublished'] ?? null),
            self::time($item['dateUpdated'] ?? null),
            mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', $description)), 0, 200, '…', 'UTF-8'),
            "https://euvd.enisa.europa.eu/vulnerability/$id",
            $slug,
            $theme,
        );
    }

    /** The directory named most: the record of an add-on also links into the code of the plugin it extends. */
    public static function slug(string $references): ?string
    {
        preg_match_all('#wordpress\.org/(?:plugins/)?browser/([a-z0-9_-]+)|wordpress\.org/(?:plugins|themes)/([a-z0-9_-]+)|/wordpress/(?:plugin|theme)/([a-z0-9_-]+)#', $references, $found);
        $count = array_count_values(array_filter(array_merge($found[1], $found[2], $found[3])));
        arsort($count);

        return $count === [] ? null : (string) array_key_first($count);
    }

    /** "Dec 24, 2026, 1:10:18 PM" */
    private static function time(mixed $date): int
    {
        return is_string($date) ? (int) strtotime($date . ' UTC') : 0;
    }

    private static function fetch(string $url): string|false
    {
        $context = stream_context_create(['http' => ['timeout' => 10, 'user_agent' => 'ThreadCare', 'follow_location' => 0]]);

        return @file_get_contents($url, false, $context, 0, 10_000_000);
    }
}
