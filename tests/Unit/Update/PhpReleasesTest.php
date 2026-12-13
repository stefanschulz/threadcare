<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use PHPUnit\Framework\TestCase;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Update\PhpReleases;

final class PhpReleasesTest extends TestCase
{
    use TempDirectory;

    private const LIST = '{"8":{"8.4":{"version":"8.4.9"},"8.5":{"version":"8.5.2"}}}';

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheHintsForAVersion(): void
    {
        $releases = new PhpReleases($this->tempDirectory());
        self::assertSame([], $releases->offers('8.4.1'), 'no list, no hint');
        $releases->refresh(100_000, static fn (): string => self::LIST);

        self::assertSame([['8.4.9', 'patch'], ['8.5.2', 'minor']], $releases->offers('8.4.1'));
        self::assertSame([], $releases->offers('8.5.2-ubuntu'));
        self::assertSame([['8.5.2', 'old']], $releases->offers('7.4.33'));
        self::assertSame([], $releases->offers('8.6.0'), 'newer than the list');
        self::assertSame([], $releases->offers('?'));
    }

    public function testItIsFetchedOnceADayAndAFailureKeepsTheList(): void
    {
        $releases = new PhpReleases($this->tempDirectory());
        $calls = 0;
        $fetch = static function () use (&$calls): string|false {
            return ++$calls === 1 ? self::LIST : false;
        };

        $releases->refresh(100_000, $fetch);
        $releases->refresh(100_000 + 3600, $fetch);
        self::assertSame(1, $calls);
        $releases->refresh(200_000, $fetch);
        $releases->refresh(200_060, $fetch);
        self::assertSame(2, $calls);
        self::assertNotSame([], $releases->offers('8.4.1'));
    }
}
