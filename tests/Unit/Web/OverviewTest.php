<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Update\PhpReleases;
use ThreadCare\Web\Overview;

final class OverviewTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testBothOffersOfTheWordPressCoreStandInOneRow(): void
    {
        $directory = $this->tempDirectory();
        $store = new SiteStore($directory);
        $site = new Site('a', 'a', 'https://a.example/?threadcare=1', str_repeat('c', 64));
        $store->save($site);
        $store->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.2.2', 'wordpress', '7.1.4', '8.3.0', -1, 0, [
            new Component('core', 'wordpress', 'WordPress', '7.1.4', '7.1.5', true),
            new Component('core', 'wordpress-major', 'WordPress (new release)', '7.1.4', '7.2', true),
        ], 1000, [])));

        $page = (new Overview($store, new PhpReleases($directory), 'token'))->detail($site, 1000);
        $installed = substr($page, (int) strpos($page, '<ul class="installed">'));
        $installed = substr($installed, 0, (int) strpos($installed, '</ul>'));

        self::assertSame(1, substr_count($installed, '<li>'));
        self::assertStringNotContainsString('new release', $installed);
        self::assertStringContainsString('7.1.5', $installed);
        self::assertStringContainsString('7.2', $installed);
    }

    public function testASingleNewerReleaseStandsInTheRowItself(): void
    {
        $directory = $this->tempDirectory();
        $store = new SiteStore($directory);
        $site = new Site('a', 'a', 'https://a.example/?threadcare=1', str_repeat('c', 64));
        $store->save($site);
        $store->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.2.2', 'wordpress', '7.1.4', '8.3.0', -1, 0, [
            new Component('core', 'wordpress', 'WordPress', '7.1.4', null, true),
            new Component('core', 'wordpress-major', 'WordPress (new release)', '7.1.4', '7.2', true),
        ], 1000, [])));

        $page = (new Overview($store, new PhpReleases($directory), 'token'))->detail($site, 1000);
        $installed = substr($page, (int) strpos($page, '<ul class="installed">'));
        $installed = substr($installed, 0, (int) strpos($installed, '</ul>'));

        self::assertSame(1, substr_count($installed, '<li>'));
        self::assertStringNotContainsString('new release', $installed);
        self::assertStringNotContainsString('class="more"', $installed);
        self::assertStringContainsString('7.2', $installed);
    }
}
