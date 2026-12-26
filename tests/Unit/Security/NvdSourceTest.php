<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Security\NvdSource;
use ThreadCare\Security\Range;

final class NvdSourceTest extends TestCase
{
    public function testAnAnswerBecomesEntries(): void
    {
        $asked = '';
        $cve = [
            'id' => 'CVE-2026-1',
            'vulnStatus' => 'Deferred',
            'published' => '2026-01-02T03:04:05.000',
            'lastModified' => '2026-01-03T03:04:05.000',
            'descriptions' => [['lang' => 'es', 'value' => 'No'], ['lang' => 'en', 'value' => "A  flaw\nin it"]],
            'affected' => [
                ['source' => 'security@wordfence.com', 'affectedData' => [['vendor' => 'acme', 'product' => 'Forms', 'versions' => [
                    ['version' => '2.0', 'lessThan' => '2.0', 'status' => 'affected'],
                    ['version' => '3.0.0 - 3.1.3', 'status' => 'affected'],
                    ['version' => '0', 'lessThanOrEqual' => '1.0.3', 'status' => 'affected'],
                    ['version' => '4.0', 'status' => 'unaffected'],
                ]]]],
                ['source' => 'another', 'affectedData' => [['vendor' => 'x', 'product' => 'forms_x', 'versions' => []]]],
            ],
            'metrics' => ['cvssMetricV31' => [
                ['source' => 'nvd@nist.gov', 'cvssData' => ['baseScore' => 5.0]],
                ['source' => 'security@wordfence.com', 'cvssData' => ['baseScore' => 8.1]],
            ]],
            'references' => [['url' => 'https://plugins.trac.wordpress.org/browser/acme-forms/trunk/x.php']],
        ];
        $source = new NvdSource('Wordfence', 'security@wordfence.com', 'wordpress', static function (string $url) use (&$asked, $cve): string {
            $asked = $url;

            return (string) json_encode(['totalResults' => 501, 'vulnerabilities' => [['cve' => $cve], ['cve' => ['id' => 'CVE-2026-2', 'vulnStatus' => 'Rejected']]]]);
        });

        $page = $source->page(0, null);

        self::assertNotNull($page);
        self::assertStringNotContainsString('lastMod', $asked);
        self::assertTrue($page['more']);
        self::assertSame(2, $page['pages'] ?? 0);
        self::assertCount(1, $page['entries']);
        $entry = $page['entries'][0];
        self::assertSame('CVE-2026-1', $entry->cve);
        self::assertSame([['vendor' => 'acme', 'name' => 'Forms', 'versions' => '0 <2.0 & 3.0.0 - 3.1.3 & 0 ≤1.0.3']], $entry->products);
        self::assertSame(8.1, $entry->score);
        self::assertSame('A flaw in it', $entry->title);
        self::assertSame('acme-forms', $entry->slug);
        self::assertTrue(Range::contains($entry->products[0]['versions'], '1.9'));
        self::assertFalse(Range::contains($entry->products[0]['versions'], '2.5'));

        $source->page(1, time() - 3600);
        self::assertStringContainsString('lastModStartDate=', $asked);
        self::assertStringContainsString('startIndex=500', $asked);
    }

    public function testNoAnswerIsNull(): void
    {
        $source = new NvdSource('Joomla', 'security@joomla.org', 'joomla', static fn (string $url): string => '<html>busy</html>');

        self::assertNull($source->page(0, null));
    }
}