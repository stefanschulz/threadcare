<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Site\Site;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ProfileChoice;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;

final class ProfileChoiceTest extends TestCase
{
    public function testWhatLooksLikeTheSiteStandsFirstAndWhatAnotherSiteHasLast(): void
    {
        $site = $this->site('a', 'Shop', 'https://www.example.org/index.php?threadcare=1');
        $connection = new Connection('safe', 'https://safe.example/', 'c', 's', 'f', [
            ['id' => 'blog', 'name' => 'Blog', 'site' => '/home/u/web/blog.example.org/public_html'],
            ['id' => 'uk', 'name' => 'British', 'site' => 'https://example.org.uk/'],
            ['id' => 'taken', 'name' => 'Another', 'site' => '/srv/another'],
            ['id' => 'mine', 'name' => 'Zebra', 'site' => '/home/u/web/example.org/public_html'],
        ]);
        $other = $this->site('b', 'Other', 'https://other.example/', ThreadSafeBackups::setting('safe', 'taken'));

        $choices = ProfileChoice::for($site, [$connection], [$site, $other]);

        self::assertSame(['Zebra', 'Blog', 'British', 'Another'], array_map(static fn (ProfileChoice $c): string => $c->label, $choices));
        self::assertSame([true, false, false, false], array_map(static fn (ProfileChoice $c): bool => $c->suggested, $choices));
        self::assertSame(['Other'], $choices[3]->usedBy);
    }

    public function testTheSameNameIsSuggestedAndTheConnectionNamedWhenThereAreSeveral(): void
    {
        $connections = [
            new Connection('one', 'https://one.example/', 'c', 's', 'f', [['id' => 'p', 'name' => 'shop', 'site' => '/srv/x']]),
            new Connection('two', 'https://two.example/', 'c', 's', 'f', []),
        ];

        $choices = ProfileChoice::for($this->site('a', 'Shop', 'https://example.org/'), $connections, []);

        self::assertSame('shop (one)', $choices[0]->label);
        self::assertTrue($choices[0]->suggested);
    }

    private function site(string $id, string $name, string $url, string $backup = ''): Site
    {
        return new Site($id, $name, $url, str_repeat('c', 64), $backup);
    }
}
