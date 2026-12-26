<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Verdict;

final class MailAndWaitTest extends TestCase
{
    public function testAnUpdateThatEndsAVulnerabilityDoesNotWaitWhereTheSiteSaysSo(): void
    {
        $component = new Component('extension', 'component::com_example:1', 'Example', '1.0.0', '1.0.1', true);
        $inventory = new Inventory('1.0.0', 'joomla', '6.0.0', '8.4.0', -1, 0, [$component], null, [], null, 'everything');
        $fixes = [$component->id => '1.0.1'];
        $verdict = static fn (bool $securityNow, array $fixes): Verdict => Planner::plan($inventory, new Rules(true, securityNow: $securityNow), [], [], 1000, null, $fixes)[0]->verdict;

        self::assertSame(Verdict::Take, $verdict(true, $fixes));
        self::assertSame(Verdict::Young, $verdict(false, $fixes));
        self::assertSame(Verdict::Young, $verdict(true, [$component->id => '0.9']));
        self::assertTrue(Rules::fromArray((new Rules(true, securityNow: true))->toArray())->securityNow);
    }
}
