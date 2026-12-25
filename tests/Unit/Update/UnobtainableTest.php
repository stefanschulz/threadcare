<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Verdict;
use ThreadCare\Site\Reading;
use ThreadCare\Update\Pending;

final class UnobtainableTest extends TestCase
{
    public function testAConnectorThatSaysNothingMeansThatTheUpdateCanBeHad(): void
    {
        $data = ['kind' => 'plugin', 'id' => 'a', 'name' => 'A', 'installed' => '1.0', 'offered' => '1.1', 'enabled' => true];
        $component = Component::fromArray($data);

        self::assertTrue($component->obtainable);
        self::assertSame($data, $component->toArray());
    }

    public function testTheFlagIsKept(): void
    {
        $component = Component::fromArray((new Component('plugin', 'a', 'A', '1.0', '1.1', true, false))->toArray());

        self::assertFalse($component->obtainable);
    }

    public function testWithoutAnOfferThereIsNothingToHave(): void
    {
        self::assertTrue((new Component('plugin', 'a', 'A', '1.0', null, true, false))->obtainable);
    }

    public function testIsCountedApart(): void
    {
        $reading = new Reading(1000, null, '', 1000, new Inventory('0.4.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'free', 'Free', '1.0.0', '1.0.1', true),
            new Component('extension', 'paid', 'Paid', '1.0.0', '1.0.1', true, false),
        ], 1000, [], null, 'everything'));

        self::assertSame('1 patch, 1 without package', Pending::summary($reading, 1000));
    }

    public function testNoRuleTakesIt(): void
    {
        $inventory = new Inventory('0.4.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'paid', 'Paid', '1.0.0', '1.0.1', true, false),
        ], 1000, [], null, 'everything');

        $plan = Planner::plan($inventory, new Rules(true), [], [], 1000);

        self::assertSame(Verdict::Unobtainable, $plan[0]->verdict);
    }

    public function testTakesNoOtherValue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Component::fromArray(['kind' => 'plugin', 'id' => 'a', 'name' => 'A', 'installed' => '1.0', 'offered' => '1.1', 'enabled' => true, 'obtainable' => 'no']);
    }
}
