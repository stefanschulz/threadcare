<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Updating\Choice;
use ThreadCare\Updating\Hindrance;
use ThreadCare\Updating\Run;

final class ChoiceTest extends TestCase
{
    public function testWhatTheSiteAllowsCanBeChosenAndTheRestSaysWhy(): void
    {
        $choice = Choice::of($this->site('none'), $this->reading('small'), null);

        self::assertNull($choice->hindrance);
        self::assertSame(['extension small', 'extension big'], array_map(static fn ($o): string => $o->key(), $choice->options));
        self::assertSame([true, false], array_map(static fn ($o): bool => $o->allowed, $choice->options));
        self::assertSame(1, $choice->free());
        self::assertTrue($choice->has('extension small'));
        self::assertFalse($choice->has('extension big'));
        self::assertFalse($choice->has('extension nothing'));
        self::assertSame(2, Choice::of($this->site('none'), $this->reading('everything'), null)->free());
    }

    public function testWhatHoldsASiteBackIsOneThingAndNothingCanBeChosenThen(): void
    {
        $run = new Run('r', 'a', 'none', 1, []);
        $blocked = Choice::of($this->site('none'), $this->reading('everything'), $run);
        self::assertSame(Hindrance::Blocked, $blocked->hindrance);
        self::assertSame($run, $blocked->blocking);
        self::assertSame(0, $blocked->free());
        self::assertFalse($blocked->has('extension small'));

        self::assertSame(Hindrance::NoBackup, Choice::of($this->site(''), $this->reading('everything'), null)->hindrance);
        self::assertSame(Hindrance::OldConnector, Choice::of($this->site('none'), $this->reading(null), null)->hindrance);
        self::assertSame(Hindrance::Nothing, Choice::of($this->site('none'), new Reading(0, null, '', null, null), null)->hindrance);
        self::assertSame(Hindrance::Nothing, Choice::of($this->site('none'), new Reading(1000, null, '', 1000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [], 1000, [], null, 'everything')), null)->hindrance);
    }

    private function site(string $backup): Site
    {
        return new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), $backup);
    }

    private function reading(?string $allows): Reading
    {
        return new Reading(1000, null, '', 1000, new Inventory($allows === null ? '0.1.0' : '0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'small', 'Small', '1.0', '1.1', true),
            new Component('extension', 'big', 'Big', '1.0', '2.0', true),
        ], 1000, [], null, $allows));
    }
}
