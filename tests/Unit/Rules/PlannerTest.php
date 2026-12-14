<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Rules;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Mode;
use ThreadCare\Rules\Planned;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Verdict;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;

final class PlannerTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testThePatchAndTheMinorUpdateAreTakenTheMajorWaits(): void
    {
        self::assertSame(
            ['patch' => Verdict::Take, 'minor' => Verdict::Take, 'major' => Verdict::Major, 'odd' => Verdict::Unknown],
            self::verdicts(new Rules(true, waitDays: 0)),
        );
        self::assertSame(Verdict::Minor, self::verdicts(new Rules(true, minor: false, waitDays: 0))['minor']);
    }

    public function testNothingIsTakenWhileTheRulesAreOff(): void
    {
        self::assertSame([Verdict::Off], array_values(array_unique(self::verdicts(new Rules()), SORT_REGULAR)));
    }

    public function testAnExceptionForAComponentWinsOverTheKind(): void
    {
        $verdicts = self::verdicts(new Rules(true, waitDays: 0, components: [
            'plugin patch' => Mode::Never,
            'plugin minor' => Mode::ByHand,
            'plugin major' => Mode::Automatic,
        ]));

        self::assertSame([Verdict::Never, Verdict::ByHand, Verdict::Take], [$verdicts['patch'], $verdicts['minor'], $verdicts['major']]);
    }

    public function testTheSiteSetsTheLimit(): void
    {
        $rules = new Rules(true, waitDays: 0, components: ['plugin major' => Mode::Automatic]);

        self::assertSame(Verdict::Site, self::verdicts($rules, 'small')['major']);
        self::assertSame(Verdict::Take, self::verdicts($rules, 'small')['patch']);
        self::assertSame(Verdict::Site, self::verdicts($rules, 'report')['patch']);
    }

    public function testAVersionWaitsFromItsFirstSighting(): void
    {
        $rules = new Rules(true);
        $plan = static fn (array $seen): Planned => Planner::plan(self::inventory(), $rules, $seen, [], self::NOW)[0];

        self::assertSame([Verdict::Young, self::NOW + 3 * 86400], [$plan([])->verdict, $plan([])->from]);
        self::assertSame(Verdict::Young, $plan(['plugin patch 1.0.1' => self::NOW - 3 * 86400 + 1])->verdict);
        self::assertSame(Verdict::Take, $plan(['plugin patch 1.0.1' => self::NOW - 3 * 86400])->verdict);
        // the age of an earlier version does not count for this one
        self::assertSame(Verdict::Young, $plan(['plugin patch 1.0.0' => 0])->verdict);
    }

    public function testARefusedVersionIsNotTakenAgain(): void
    {
        $plan = Planner::plan(self::inventory(), new Rules(true, waitDays: 0), [], ['plugin patch 1.0.1'], self::NOW);

        self::assertSame([Verdict::Refused, Verdict::Take], [$plan[0]->verdict, $plan[1]->verdict]);
    }

    public function testWhatHoldsASiteBack(): void
    {
        $fresh = new Reading(self::NOW, null, '', self::NOW, self::inventory());
        $hold = static fn (string $backup, Reading $reading, bool $blocked = false, bool $on = true): ?string
            => Planner::hold(new Site('a', 'A', 'https://a.example/', str_repeat('c', 64), $backup), new Rules($on), $reading, $blocked, self::NOW);

        self::assertNull($hold('threadsafe:x/y', $fresh));
        self::assertNotNull($hold('threadsafe:x/y', $fresh, on: false));
        self::assertNotNull($hold('threadsafe:x/y', $fresh, blocked: true));
        self::assertNotNull($hold('', $fresh));
        self::assertNotNull($hold('none', $fresh));
        self::assertNotNull($hold('threadsafe:x/y', new Reading()));
        self::assertNotNull($hold('threadsafe:x/y', new Reading(self::NOW, null, '', self::NOW, self::inventory('report'))));
    }

    public function testRulesAreStoredAndGoWithTheSite(): void
    {
        $directory = sys_get_temp_dir() . '/tc-rules-' . bin2hex(random_bytes(4));
        $store = new SiteStore($directory);
        $rules = new Rules(true, false, 7, ['plugin patch' => Mode::Never]);

        self::assertEquals(new Rules(), $store->rules('a'));
        $store->saveRules('a', $rules);
        self::assertEquals($rules, $store->rules('a'));
        $store->remove('a');
        self::assertEquals(new Rules(), $store->rules('a'));
    }

    public function testFirstSightingsAndRefusalsLastAsLongAsTheVersionIsOffered(): void
    {
        $store = new SiteStore(sys_get_temp_dir() . '/tc-sight-' . bin2hex(random_bytes(4)));
        $read = static fn (int $at, Inventory $inventory) => $store->saveReading('a', new Reading($at, null, '', $at, $inventory));
        $patch = 'plugin patch 1.0.1';

        $read(100, self::inventory());
        $store->refuse('a', $patch);
        $read(200, self::inventory());
        // a failed reading says nothing about what is offered
        $store->saveReading('a', new Reading(300, SiteState::Unreachable, 'gone', 200, null));
        self::assertSame(100, $store->seen('a')[$patch]);
        self::assertSame([$patch], $store->refused('a'));

        $read(400, new Inventory('0.3.0', 'wordpress', '7.1', '8.4.0', -1, 0, [new Component('plugin', 'patch', 'patch', '1.0.0', '1.0.2', true)], 400, []));
        self::assertSame(['plugin patch 1.0.2' => 400], $store->seen('a'));
        self::assertSame([], $store->refused('a'));
    }

    public function testWhatIsNotUnderstoodIsTheCarefulChoice(): void
    {
        $rules = Rules::fromArray(['on' => 'yes', 'waitDays' => -1, 'components' => ['plugin x' => 'sometimes']]);

        self::assertEquals(new Rules(false, false, Rules::WAIT_DAYS, ['plugin x' => Mode::ByHand]), $rules);
    }

    /** @return array<string, Verdict> */
    private static function verdicts(Rules $rules, string $allows = 'everything'): array
    {
        $verdicts = [];
        foreach (Planner::plan(self::inventory($allows), $rules, [], [], self::NOW) as $planned) {
            $verdicts[$planned->component->id] = $planned->verdict;
        }

        return $verdicts;
    }

    private static function inventory(string $allows = 'everything'): Inventory
    {
        $components = [];
        foreach (['patch' => '1.0.1', 'minor' => '1.1.0', 'major' => '2.0.0', 'odd' => '1.1.0-beta', 'none' => null] as $id => $offered) {
            $components[] = new Component('plugin', $id, $id, '1.0.0', $offered, true);
        }

        return new Inventory('0.3.0', 'wordpress', '7.1', '8.4.0', -1, 0, $components, self::NOW, [], null, $allows);
    }
}
