<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

final class SiteStoreTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testARemovedSiteTakesItsHistoryWithIt(): void
    {
        $data = $this->tempDirectory();
        $store = new SiteStore($data);
        $store->save($this->site('shop'));
        $runs = new RunStore($data);
        $runs->save(new Run('r1', 'shop', 'none', 1000, [new Item('extension', 'x', '1.0', '1.1')]));
        $runs->stop('shop', 'r1');

        $store->remove('shop');

        self::assertDirectoryDoesNotExist("$data/runs/shop");
        $store->save($this->site($store->freeId('Shop')));
        self::assertSame([], $runs->of('shop'));
        self::assertNull($runs->blocking('shop'));
    }

    public function testANewSiteDoesNotTakeOverWhatAnEarlierOneLeftBehind(): void
    {
        $data = $this->tempDirectory();
        $store = new SiteStore($data);
        $runs = new RunStore($data);
        // as a removal before 1.9 left it: a history without a site
        $runs->save(new Run('r1', 'shop', 'none', 1000, [new Item('extension', 'x', '1.0', '1.1')]));

        self::assertSame('shop', $store->freeId('Shop'));

        self::assertSame([], $runs->of('shop'));
    }

    private function site(string $id): Site
    {
        return new Site($id, 'Shop', 'https://shop.example/?threadcare=1', str_repeat('c', 64), 'none');
    }
}
