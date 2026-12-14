<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Rules;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Timing;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Window;

final class WindowTest extends TestCase
{
    public function testTheWindowIsOpenFromItsStartToBeforeItsEnd(): void
    {
        $window = new Window();

        self::assertFalse($window->contains(self::at('2026-12-14 01:59'), self::berlin()));
        self::assertTrue($window->contains(self::at('2026-12-14 02:00'), self::berlin()));
        self::assertTrue($window->contains(self::at('2026-12-14 04:59'), self::berlin()));
        self::assertFalse($window->contains(self::at('2026-12-14 05:00'), self::berlin()));
        // the time zone counts, not UTC
        self::assertFalse($window->contains(self::at('2026-12-14 02:00'), new DateTimeZone('UTC')));
    }

    public function testAWindowPastMidnightBelongsToTheDayItBeginsOn(): void
    {
        // 2026-12-14 is a Monday
        $window = new Window([1], '23:00', '01:00');

        self::assertTrue($window->contains(self::at('2026-12-15 00:30'), self::berlin()));
        self::assertFalse($window->contains(self::at('2026-12-14 00:30'), self::berlin()));
    }

    public function testItSaysWhenItOpensNext(): void
    {
        $window = new Window([1]);

        self::assertSame(self::at('2026-12-21 02:00'), $window->next(self::at('2026-12-14 05:00'), self::berlin()));
        self::assertSame(self::at('2026-12-14 02:00'), $window->next(self::at('2026-12-13 12:00'), self::berlin()));
        self::assertNull((new Window([]))->next(self::at('2026-12-14 03:00'), self::berlin()));
    }

    public function testAStoredWindowThatIsNotUnderstoodNeverOpens(): void
    {
        self::assertNull(Rules::fromArray(['on' => true])->window);
        self::assertEquals(new Window([]), Rules::fromArray(['window' => ['days' => [1], 'from' => '25:00', 'to' => '05:00']])->window);
        $own = new Rules(true, window: new Window([6, 7], '22:00', '23:00'));
        self::assertEquals($own, Rules::fromArray($own->toArray()));
    }

    public function testTheInstallationHasADefaultThatASiteReplaces(): void
    {
        $store = new TimingStore(sys_get_temp_dir() . '/tc-timing-' . bin2hex(random_bytes(4)));
        self::assertEquals(new Timing(), $store->load());

        $store->save(new Timing('Europe/Berlin', new Window([7], '01:00', '02:00')));
        $timing = $store->load();

        self::assertSame('Europe/Berlin', $timing->zone()->getName());
        self::assertSame('01:00', $timing->windowFor(new Rules())->from);
        self::assertSame('22:00', $timing->windowFor(new Rules(window: new Window([1], '22:00', '23:00')))->from);
    }

    private static function berlin(): DateTimeZone
    {
        return new DateTimeZone('Europe/Berlin');
    }

    private static function at(string $local): int
    {
        return (new DateTimeImmutable($local, self::berlin()))->getTimestamp();
    }
}
