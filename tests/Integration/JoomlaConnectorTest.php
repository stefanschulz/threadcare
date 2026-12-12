<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;

/** Against the Joomla test sites: tests/stack/seed-joomla.sh, then tests/stack/pair-joomla.sh. */
final class JoomlaConnectorTest extends ConnectorTestCase
{
    public static function sites(): iterable
    {
        yield 'Joomla 5' => ['joomla5'];
        yield 'Joomla 6' => ['joomla6'];
        yield 'Joomla 5 on PHP 8.1' => ['joomlafloor'];
    }

    #[DataProvider('sites')]
    public function testTheInventory(string $site): void
    {
        $inventory = $this->inventory($site);

        self::assertSame('joomla', $inventory->system);
        $core = $inventory->components[0];
        self::assertSame(['core', $inventory->version], [$core->kind, $core->installed]);
        self::assertNotNull($core->offered, 'the test images are not the newest releases');
        self::assertSame([], $inventory->problems);
        $ids = array_map(static fn ($c) => "$c->kind $c->id", $inventory->components);
        self::assertContains('extension plugin:system:threadcare:0', $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }
}
