<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use ThreadCare\Core\Version;

final class VersionTest extends TestCase
{
    public function testTheVersionIsASemanticVersion(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', Version::CURRENT);
    }
}
