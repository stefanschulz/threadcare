<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Remote\Checker;
use ThreadCare\Rules\Mode;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Timing;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Window;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;

final class AutopilotTest extends TestCase
{
    use TempDirectory;

    /** 2027-01-15 08:00 UTC */
    private const NOW = 1_800_000_000;

    private Site $site;
    private SiteStore $sites;
    private RunStore $runs;
    private Autopilot $autopilot;
    private TimingStore $timing;

    protected function setUp(): void
    {
        $directory = $this->tempDirectory();
        $this->sites = new SiteStore($directory);
        $this->runs = new RunStore($directory);
        $this->site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), 'threadsafe:x/y');
        $this->sites->save($this->site);
        $fake = new FakeSite();
        (new Checker($this->sites, $fake))->check($this->site, self::NOW);
        $this->timing = new TimingStore($directory);
        $this->timing->save(new Timing('UTC', new Window(from: '00:00', to: '00:00')));
        // the source is never asked: a run is only started here
        $runner = new Runner($this->sites, $this->runs, $fake, new SiteCheck($fake), new NoBackup());
        $this->autopilot = new Autopilot($this->sites, $this->runs, $runner, $this->timing);
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testNothingStartsWhileTheRulesAreOff(): void
    {
        self::assertSame(0, $this->autopilot->run(self::NOW));
    }

    public function testARunIsStartedForWhatTheRulesTakeAndOnlyOnceADay(): void
    {
        $this->sites->saveRules('a', new Rules(true, waitDays: 0, components: ['extension two' => Mode::ByHand]));

        self::assertSame(1, $this->autopilot->run(self::NOW));
        $run = $this->runs->of('a')[0];
        self::assertTrue($run->byRules);
        self::assertSame(['one'], array_column($run->items, 'id'));

        $run->state = Run::DONE;
        $this->runs->save($run);
        self::assertSame(0, $this->autopilot->run(self::NOW + 60));
        self::assertSame(1, $this->autopilot->run(self::NOW + Autopilot::PAUSE));
    }

    public function testOutsideTheWindowNothingStarts(): void
    {
        $this->sites->saveRules('a', new Rules(true, waitDays: 0));
        $this->timing->save(new Timing('UTC', new Window(from: '02:00', to: '05:00')));

        self::assertSame(0, $this->autopilot->run(self::NOW));
    }

    public function testAVersionThatStillWaitsIsLeft(): void
    {
        $this->sites->saveRules('a', new Rules(true));

        self::assertSame(0, $this->autopilot->run(self::NOW));
    }
}
