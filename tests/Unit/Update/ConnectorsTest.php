<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Update\Connectors;

final class ConnectorsTest extends TestCase
{
    public function testTheSourcesSayTheirVersions(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/D', (string) Connectors::latest('joomla'));
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/D', (string) Connectors::latest('wordpress'));
        self::assertNull(Connectors::latest(''));
    }

    public function testOnlyAnOlderConnectorHasANewerOne(): void
    {
        $latest = (string) Connectors::latest('wordpress');

        self::assertSame($latest, Connectors::newer('wordpress', '0.0.1'));
        self::assertNull(Connectors::newer('wordpress', $latest));
        self::assertNull(Connectors::newer('wordpress', '999.0.0'));
    }

    public function testAConnectorJustUpdatedIsTheVersionItsSystemLists(): void
    {
        $inventory = static fn (string $said, string $listed): Inventory => new Inventory($said, 'joomla', '6.0.0', '8.4.0', -1, 0, [
            new Component('extension', 'plugin:system:other:0', 'Other', '9.0.0', null, true),
            new Component('extension', 'plugin:system:threadcare:0', 'ThreadCare', $listed, null, true),
        ], 1000, []);

        self::assertSame('0.4.0', Connectors::installed($inventory('0.3.0', '0.4.0')));
        self::assertSame('0.4.0', Connectors::installed($inventory('0.4.0', '')));
        self::assertSame('0.4.0', Connectors::installed($inventory('0.4.0', '0.3.0')));
    }
}
