<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Remote\Browser;
use ThreadCare\Site\Site;
use ThreadCare\Updating\SiteCheck;

final class SiteCheckTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTheTextSetForASiteIsFoundAsItIsReadAndAsItIsWritten(string $page, string $text, bool $found): void
    {
        $browser = new class ($page) implements Browser {
            public function __construct(private readonly string $page)
            {
            }

            public function get(string $url): array
            {
                return [200, $this->page, ''];
            }
        };
        $site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), checkText: $text);

        $problems = (new SiteCheck($browser))->check($site, 'joomla')['problems'];

        self::assertSame($found ? [] : ['The front page does not show the text set for this site.'], $problems);
    }

    /** @return list<array{string, string, bool}> */
    public static function texts(): array
    {
        return [
            ['<h1>M&uuml;ller &amp; S&ouml;hne</h1>', 'Müller & Söhne', true],
            ['<h1>Müller &amp; Söhne</h1>', 'Müller & Söhne', true],
            ['<h1>Tom&#039;s &quot;shop&quot;</h1>', 'Tom\'s "shop"', true],
            // a text with markup is still looked up in the page as it was sent
            ['<h1 class="brand">Shop</h1>', 'class="brand">Shop', true],
            ['<p>M&uuml;ller &amp; S&ouml;hne</p>', 'M&uuml;ller', true],
            ['<h1>M&uuml;ller</h1>', 'Müller & Söhne', false],
        ];
    }
}
