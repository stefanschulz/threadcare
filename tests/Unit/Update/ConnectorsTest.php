<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use PHPUnit\Framework\TestCase;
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
}
