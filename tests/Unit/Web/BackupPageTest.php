<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use LogicException;
use PHPUnit\Framework\TestCase;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;
use ThreadCare\Web\BackupPage;
use ThreadCare\Web\Request;

final class BackupPageTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testAConnectionIsATileThatSaysWhoUsesItsProfiles(): void
    {
        $directory = $this->tempDirectory();
        $connections = new ConnectionStore($directory);
        $sites = new SiteStore($directory);
        $page = static fn (): string => (new BackupPage($connections, $sites, static fn () => throw new LogicException('not asked'), new Request('GET', [], []), 'token'))->handle()->body;

        self::assertStringContainsString('class="tile new" popovertarget="edit-connect"', $page());

        $connections->save(new Connection('safe', 'https://safe.example/', 'c', 's', 'f', [
            ['id' => 'one', 'name' => 'One', 'site' => '/web/one.example.org'],
            ['id' => 'two', 'name' => 'Two', 'site' => '/web/two.example.org'],
        ]));
        $sites->save(new Site('a', 'Shop', 'https://a.example/', str_repeat('c', 64), ThreadSafeBackups::setting('safe', 'two')));
        $html = $page();

        self::assertStringNotContainsString('tile new', $html);
        self::assertStringContainsString('<details open><summary>2 profiles, 1 in use</summary>', $html);
        self::assertStringContainsString('<th scope="row">Two</th><td>/web/two.example.org</td><td>Shop</td>', $html);
        self::assertStringContainsString('popovertarget="edit-remove-safe"', $html);
    }
}
