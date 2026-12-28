<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Remote;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Presence;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;

final class PresenceAskerTest extends TestCase implements Transport
{
    use TempDirectory;

    private const BACKEND = '/wp-admin/admin-ajax.php?action=threadcare';

    /** @var list<string> */
    private array $asked = [];

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function post(string $url, array $headers, string $body): array
    {
        $this->asked[] = $url;

        return str_contains($url, 'admin-ajax') ? [403, ''] : [200, (new Presence(1, 5, 900))->toJson()];
    }

    public function testAClosedBackendLeavesThePairedAddress(): void
    {
        $store = new SiteStore($this->tempDirectory());
        $site = new Site('a', 'A', 'https://a.example/?threadcare=1', str_repeat('c', 64));
        $store->save($site);
        $inventory = new Inventory('0.7.0', 'wordpress', '7.0', '8.3.0', -1, 0, [], 1, [], self::BACKEND);
        $store->saveReading('a', new Reading(1, null, '', 1, $inventory));

        self::assertSame(1, (new PresenceAsker($store, $this))->ask($site)->active);
        self::assertSame(['https://a.example' . self::BACKEND, 'https://a.example/?threadcare=1'], $this->asked);
    }
}
