<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Security\Range;

final class RangeTest extends TestCase
{
    #[DataProvider('ranges')]
    public function testTheWordingsOfTheSources(string $range, string $version, ?bool $affected): void
    {
        self::assertSame($affected, Range::contains($range, $version));
    }

    /** @return list<array{string, string, bool|null}> */
    public static function ranges(): array
    {
        return [
            ['1.0-6.4.8', '6.4.8', true],
            ['1.0-6.4.8', '6.4.9', false],
            ['1.0 – 2.0', '1.5', true],
            ['0 ≤2.9.4', '2.9.4', true],
            ['0 <3.7.2', '3.7.2', false],
            ['2.0 <2.5', '1.9', false],
            ['n/a ≤≤ 1.2', '1.2', true],
            ['≤1.2', '1.3', false],
            ['1.0 & 2.0-2.3', '2.1', true],
            ['1.0.0', '1.0.1', false],
            ['patch: 4', '1.0', null],
            ['all versions & 1.0', '2.0', null],
            ['', '1.0', null],
            ['1.0-2.0', '', null],
            // zeros at the end of a number name the same version
            ['0 ≤2.9', '2.9.0', true],
            ['1.0-6.4', '6.4.0', true],
            ['1.0.0-2.0', '1.0', true],
            ['1.2.3', '1.2.3.0', true],
            ['0 <3.7.0', '3.7', false],
            // what follows the number counts: a pre-release comes before its version
            ['<2.0', '2.0-beta1', true],
            ['<2.0', '2.0.0-beta1', true],
            ['1.0-2.0.5', '2.0.5.1', false],
            ['<1.10', '1.1', true],
        ];
    }
}
