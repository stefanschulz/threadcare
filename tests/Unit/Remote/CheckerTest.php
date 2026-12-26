<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Remote;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;

final class CheckerTest extends TestCase implements Transport
{
    use TempDirectory;

    private const BACKEND = '/wp-admin/admin-ajax.php?action=threadcare';

    private bool $closed = false;
    private ?string $garbage = null;
    /** @var list<string> */
    private array $asked = [];
    private ?SiteStore $removed = null;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function post(string $url, array $headers, string $body): array
    {
        $this->asked[] = $url;
        $this->removed?->remove('a');
        if ($this->closed && str_contains($url, 'admin-ajax')) {
            return [403, ''];
        }

        if ($this->garbage !== null) {
            return [200, $this->garbage];
        }

        return [200, (new Inventory('0.2.0', 'wordpress', '7.0', '8.3.0', -1, 0, [], 1, [], self::BACKEND))->toJson()];
    }

    public function testWordPressIsReadInItsBackendOnTheSameHost(): void
    {
        [$checker, $site] = $this->site();

        $checker->check($site, 1000);
        self::assertSame(['https://a.example:8443/?threadcare=1', 'https://a.example:8443' . self::BACKEND], $this->asked);

        $this->asked = [];
        self::assertSame([], $checker->check($site, 2000)->inventory?->problems);
        self::assertSame(['https://a.example:8443' . self::BACKEND], $this->asked);
    }

    public function testAClosedBackendLeavesThePairedAddressAndSaysSo(): void
    {
        $this->closed = true;
        [$checker, $site] = $this->site();

        foreach ([1000, 2000] as $now) {
            $reading = $checker->check($site, $now);
            self::assertNull($reading->failure);
            self::assertStringContainsString('backend', implode(' ', $reading->inventory->problems ?? []));
            self::assertStringContainsString('answered 403', implode(' ', $reading->inventory->problems ?? []));
        }
        // the second time the backend is not tried twice
        self::assertCount(4, $this->asked);
    }

    public function testNothingIsKeptOfASiteThatWasRemovedWhileItWasRead(): void
    {
        $data = $this->tempDirectory();
        $store = new SiteStore($data);
        $site = new Site('a', 'a', 'https://a.example:8443/?threadcare=1', str_repeat('c', 64));
        $store->save($site);
        $this->removed = $store;

        (new Checker($store, $this))->check($site, 1000);

        self::assertFileDoesNotExist("$data/readings/a.json");
        self::assertFileDoesNotExist("$data/sightings/a.json");
    }

    public function testAnAnswerThatIsNoInventoryShowsItsBeginning(): void
    {
        $this->garbage = "\xEF\xBB\xBF\nNotice: \xff{}";
        [$checker, $site] = $this->site();

        self::assertStringContainsString('begins: "\ufeff\nNotice: ?{}"', $checker->check($site, 1000)->error);
    }

    /** @return array{Checker, Site} */
    private function site(): array
    {
        $store = new SiteStore($this->tempDirectory());
        $site = new Site('a', 'a', 'https://a.example:8443/?threadcare=1', str_repeat('c', 64));
        $store->save($site);

        return [new Checker($store, $this), $site];
    }
}
