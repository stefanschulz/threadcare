<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Security\EuvdSource;

final class EuvdSourceTest extends TestCase
{
    public function testAnAnswerBecomesEntries(): void
    {
        $asked = [];
        $source = new EuvdSource('Wordfence', 'wordpress', static function (string $url) use (&$asked): string {
            $asked[] = $url;

            return (string) json_encode(['total' => 101, 'items' => [[
                'id' => 'EUVD-2026-1',
                'description' => "Example  Forms\nfor WordPress is vulnerable.",
                'datePublished' => 'Dec 24, 2026, 1:10:18 PM',
                'dateUpdated' => 'Dec 25, 2026, 1:10:18 PM',
                'baseScore' => 8.3,
                'aliases' => "GHSA-aaaa-bbbb-cccc\nCVE-2026-1000\n",
                'references' => "https://plugins.trac.wordpress.org/browser/example-addon/a.php\nhttps://plugins.trac.wordpress.org/browser/example-addon/b.php\nhttps://plugins.trac.wordpress.org/browser/example-forms/c.php",
                'enisaIdProduct' => [['product' => ['name' => 'Addon for Example Forms'], 'product_version' => '0 ≤1.2']],
                'enisaIdVendor' => [['vendor' => ['name' => 'Example Vendor']]],
            ], ['id' => 'not one of theirs']]]);
        });

        $page = $source->page(0, gmmktime(10, 0, 0, 12, 20, 2026) ?: null);

        self::assertNotNull($page);
        self::assertSame(['https://euvdservices.enisa.europa.eu/api/search?assigner=Wordfence&size=100&page=0&fromUpdatedDate=2026-12-20'], $asked);
        self::assertTrue($page['more']);
        self::assertCount(1, $page['entries']);
        $entry = $page['entries'][0];
        self::assertSame('CVE-2026-1000', $entry->cve);
        self::assertSame([['vendor' => 'Example Vendor', 'name' => 'Addon for Example Forms', 'versions' => '0 ≤1.2']], $entry->products);
        self::assertSame('example-addon', $entry->slug);
        self::assertFalse($entry->theme);
        self::assertSame(8.3, $entry->score);
        self::assertSame(gmmktime(13, 10, 18, 12, 24, 2026), $entry->published);
        self::assertSame('Example Forms for WordPress is vulnerable.', $entry->title);
    }

    public function testAnythingElseIsNoAnswer(): void
    {
        foreach ([false, '', '<html>Application Unavailable</html>', '{"items": []}'] as $answer) {
            self::assertNull((new EuvdSource('Joomla', 'joomla', static fn (): string|false => $answer))->page(0, null));
        }
    }
}
