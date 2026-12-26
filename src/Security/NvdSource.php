<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use Closure;

/**
 * The records of one issuer in the National Vulnerability Database of NIST. The service asks to be named: "This product uses
 * data from the NVD API but is not endorsed or certified by the NVD." Without a key it allows 5 requests in 30 seconds.
 */
final class NvdSource implements Source
{
    private const URL = 'https://services.nvd.nist.gov/rest/json/cves/2.0';
    /** smaller than the service allows: a page of 2000 takes more memory than a small host has */
    private const SIZE = 500;
    /** the widest range of changes the service answers */
    private const SINCE_MOST = 119 * 86400;

    /** @var Closure(string): (string|false) */
    private readonly Closure $fetch;

    /**
     * @param string                                  $issuer   as a source is named: "Joomla", "Wordfence"
     * @param string                                  $assigner as the database knows it
     * @param (Closure(string): (string|false))|null $fetch
     */
    public function __construct(private readonly string $issuer, private readonly string $assigner, private readonly string $system, ?Closure $fetch = null)
    {
        $this->fetch = $fetch ?? self::fetch(...);
    }

    public function key(): string
    {
        return 'nvd-' . strtolower($this->issuer);
    }

    public function name(): string
    {
        return "NVD (NIST), from $this->issuer";
    }

    public function system(): string
    {
        return $this->system;
    }

    public function pause(): int
    {
        return 6;
    }

    public function page(int $page, ?int $since): ?array
    {
        $query = ['sourceIdentifier' => $this->assigner, 'resultsPerPage' => self::SIZE, 'startIndex' => $page * self::SIZE];
        if ($since !== null) {
            $now = time();
            $query += [
                'lastModStartDate' => gmdate('Y-m-d\TH:i:s.000\Z', max($since, $now - self::SINCE_MOST)),
                'lastModEndDate' => gmdate('Y-m-d\TH:i:s.000\Z', $now),
            ];
        }
        $answer = ($this->fetch)(self::URL . '?' . http_build_query($query));
        $data = is_string($answer) ? json_decode($answer, true) : null;
        if (!is_array($data) || !is_array($data['vulnerabilities'] ?? null) || !is_int($data['totalResults'] ?? null)) {
            return null;
        }
        $entries = [];
        foreach ($data['vulnerabilities'] as $item) {
            $entry = is_array($item) && is_array($item['cve'] ?? null) ? $this->entry($item['cve']) : null;
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return [
            'entries' => $entries,
            'more' => $data['vulnerabilities'] !== [] && ($page + 1) * self::SIZE < $data['totalResults'],
            'pages' => (int) ceil($data['totalResults'] / self::SIZE),
        ];
    }

    /** @param array<mixed> $cve */
    private function entry(array $cve): ?Entry
    {
        $id = $cve['id'] ?? null;
        if (!is_string($id) || preg_match('/^CVE-\d{4}-\d+$/D', $id) !== 1 || ($cve['vulnStatus'] ?? '') === 'Rejected') {
            return null;
        }
        $products = [];
        foreach (is_array($cve['affected'] ?? null) ? $cve['affected'] : [] as $from) {
            // only what the issuer itself says: others word products differently
            if (($from['source'] ?? '') !== $this->assigner) {
                continue;
            }
            foreach (is_array($from['affectedData'] ?? null) ? $from['affectedData'] : [] as $affected) {
                $name = $affected['product'] ?? null;
                if (is_string($name) && $name !== '') {
                    $vendor = $affected['vendor'] ?? '';
                    $products[] = ['vendor' => is_string($vendor) ? $vendor : '', 'name' => $name, 'versions' => self::versions($affected['versions'] ?? null)];
                }
            }
        }
        $urls = [];
        foreach (is_array($cve['references'] ?? null) ? $cve['references'] : [] as $reference) {
            $urls[] = is_string($reference['url'] ?? null) ? $reference['url'] : '';
        }
        $references = implode("\n", $urls);
        $wordpress = $this->system === 'wordpress';
        $theme = $wordpress && (preg_match('#themes\.trac\.wordpress\.org|wordpress\.org/themes/|/wordpress/theme/#', $references) === 1
            || preg_grep('/\btheme$/i', array_column($products, 'name')) !== []);
        $description = '';
        foreach (is_array($cve['descriptions'] ?? null) ? $cve['descriptions'] : [] as $text) {
            if (($text['lang'] ?? '') === 'en' && is_string($text['value'] ?? null)) {
                $description = $text['value'];
                break;
            }
        }

        return new Entry(
            $id,
            $id,
            $products,
            self::score($cve['metrics'] ?? null, $this->assigner),
            self::time($cve['published'] ?? null),
            self::time($cve['lastModified'] ?? null),
            mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', $description)), 0, 200, '…', 'UTF-8'),
            "https://nvd.nist.gov/vuln/detail/$id",
            $wordpress ? EuvdSource::slug($references) : null,
            $theme,
        );
    }

    /** As {@see Range} reads it: "1.0 - 2.3", "0 <3.7.2", "0 ≤2.9.4", several joined by "&". */
    private static function versions(mixed $versions): string
    {
        $ranges = [];
        foreach (is_array($versions) ? $versions : [] as $one) {
            if (!is_array($one) || ($one['status'] ?? '') !== 'affected' || !is_string($one['version'] ?? null)) {
                continue;
            }
            $from = $one['version'];
            $below = $one['lessThan'] ?? null;
            $upTo = $one['lessThanOrEqual'] ?? null;
            $end = is_string($below) ? $below : (is_string($upTo) ? $upTo : null);
            if ($end === null) {
                $ranges[] = $from;
                continue;
            }
            // some records give the fixed version as the beginning too
            if (preg_match('/^\d/', $from) !== 1 || version_compare($from, $end, is_string($below) ? '>=' : '>')) {
                $from = '0';
            }
            $ranges[] = $from . (is_string($below) ? ' <' : ' ≤') . $end;
        }

        return implode(' & ', $ranges);
    }

    /** The issuer's score where it gives one, else that of NIST. */
    private static function score(mixed $metrics, string $assigner): ?float
    {
        $found = null;
        foreach (['cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30'] as $version) {
            foreach (is_array($metrics) && is_array($metrics[$version] ?? null) ? $metrics[$version] : [] as $metric) {
                $score = $metric['cvssData']['baseScore'] ?? null;
                if (is_int($score) || is_float($score)) {
                    if (($metric['source'] ?? '') === $assigner) {
                        return (float) $score;
                    }
                    $found ??= (float) $score;
                }
            }
        }

        return $found;
    }

    private static function time(mixed $date): int
    {
        return is_string($date) ? (int) strtotime($date . ' UTC') : 0;
    }

    private static function fetch(string $url): string|false
    {
        $context = stream_context_create(['http' => ['timeout' => 15, 'user_agent' => 'ThreadCare', 'follow_location' => 0]]);

        return @file_get_contents($url, false, $context, 0, 10_000_000);
    }
}
