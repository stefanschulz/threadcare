<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use ThreadCare\Protocol\Inventory;

/** Against the WordPress test sites: tests/stack/seed-wordpress.sh, then tests/stack/pair-wordpress.sh. */
final class WordPressConnectorTest extends ConnectorTestCase
{
    public static function sites(): iterable
    {
        yield 'WordPress 7' => ['wordpress7'];
        yield 'WordPress 6' => ['wordpress6'];
        yield 'WordPress 6.0 on PHP 7.4' => ['wordpressfloor'];
    }

    #[DataProvider('sites')]
    public function testTheInventory(string $site): void
    {
        $inventory = $this->inventory($site);

        self::assertSame('wordpress', $inventory->system);
        self::assertSame([], $inventory->problems);
        self::assertNotNull($inventory->checkedAt);
        $offers = [];
        foreach ($inventory->components as $c) {
            $offers["$c->kind $c->id"] = $c->offered;
        }
        self::assertCount(count($inventory->components), $offers, 'ids are unique');
        self::assertArrayHasKey('plugin threadcare-connector/threadcare-connector.php', $offers);
        // the images are not the newest releases: a maintenance release of the branch and a newer major one
        self::assertNotNull($offers['core wordpress'] ?? null);
        if (version_compare($inventory->version, '7.0', '<')) {
            self::assertNotNull($offers['core wordpress-major'] ?? null);
        }
    }

    #[DataProvider('sites')]
    public function testAnUpdaterOfTheBackendIsSeenThereOnly(string $site): void
    {
        $offered = static function (Inventory $inventory): ?string {
            foreach ($inventory->components as $c) {
                if ($c->id === 'tc-backend-only.php') {
                    return $c->offered;
                }
            }
            self::fail('The test plugin is missing: tests/stack/pair-wordpress.sh');
        };
        $front = $this->inventory($site);
        self::assertSame('/wp-admin/admin-ajax.php?action=threadcare', $front->backend);
        [$url] = $this->pairing($site);
        $backend = preg_replace('#^(https?://[^/]+).*#', '$1', $url) . $front->backend;
        $secret = $this->pairing($site)[1];

        [$status, $body] = $this->post($backend, $secret);
        self::assertSame(200, $status, $body);
        self::assertSame('1.1.0', $offered(Inventory::fromJson($body)));

        self::assertSame([400, '0'], $this->post($backend, str_repeat('0', 64)), 'refused as an unknown action');
    }
}
