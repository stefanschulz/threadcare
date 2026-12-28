<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Protocol\Presence;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\Transport;
use ThreadCare\Rules\Mode;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\Timing;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Window;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\HeldBack;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;

final class AutopilotTest extends TestCase implements Transport
{
    use TempDirectory;

    /** 2027-01-15 08:00 UTC */
    private const NOW = 1_800_000_000;

    /** How many the site says are at work; null for a connector that cannot say. */
    private ?int $there = 0;
    private int $asked = 0;
    private FakeSite $fake;
    /** @var list<string> */
    private array $mails = [];

    public function post(string $url, array $headers, string $body): array
    {
        $this->asked++;

        return $this->there === null ? [404, ''] : [200, (new Presence($this->there, null, 900))->toJson()];
    }

    public function send(string $subject): void
    {
        $this->mails[] = $subject;
    }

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
        $this->fake = $fake;
        (new Checker($this->sites, $fake))->check($this->site, self::NOW);
        $this->timing = new TimingStore($directory);
        $this->timing->save(new Timing('UTC', new Window(from: '00:00', to: '00:00')));
        // the source is never asked: a run is only started here
        $runner = new Runner($this->sites, $this->runs, $fake, new SiteCheck($fake), new NoBackup());
        (new MailSettings('to@example.org', 'from@example.org'))->save($directory);
        $mailer = new class ($this) implements Mailer {
            public function __construct(private readonly AutopilotTest $test) {}

            public function send(string $subject, string $text): void
            {
                $this->test->send($subject);
            }
        };
        $held = new HeldBack($this->sites, $directory, static fn (): Mailer => $mailer);
        $this->autopilot = new Autopilot($this->sites, $this->runs, $runner, $this->timing, null, new PresenceAsker($this->sites, $this), $held);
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

    public function testWhileSomebodyIsAtWorkNoRunStarts(): void
    {
        $this->sites->saveRules('a', new Rules(true, waitDays: 0));
        $this->there = 1;

        self::assertSame(0, $this->autopilot->run(self::NOW));
        self::assertSame(0, $this->autopilot->run(self::NOW + 600));
        self::assertSame(1, $this->sites->held('a')['count'] ?? 0, 'one window, however often it is asked');

        $this->there = 0;
        self::assertSame(1, $this->autopilot->run(self::NOW + 1200));
        self::assertNull($this->sites->held('a'));
    }

    public function testASiteThatCannotSayIsUpdated(): void
    {
        $this->sites->saveRules('a', new Rules(true, waitDays: 0));
        $this->there = null;

        self::assertSame(1, $this->autopilot->run(self::NOW));
    }

    public function testNobodyIsAskedWhenNothingIsToBeDone(): void
    {
        $this->sites->saveRules('a', new Rules(true));

        $this->autopilot->run(self::NOW);
        self::assertSame(0, $this->asked);
    }

    public function testAfterThreeWindowsHeldBackOneMailSaysSo(): void
    {
        $this->sites->saveRules('a', new Rules(true, waitDays: 0));
        $this->there = 2;

        // read anew each day: after a day the rules would not act on the old reading
        $day = function (int $n): void {
            (new Checker($this->sites, $this->fake))->check($this->site, self::NOW + $n * 86400);
            $this->autopilot->run(self::NOW + $n * 86400);
        };
        array_map($day, [0, 1, 2]);
        self::assertSame([], $this->mails);
        array_map($day, [3, 4]);
        self::assertSame(['ThreadCare: updates wait, somebody is at work'], $this->mails);
    }

    public function testAVersionThatStillWaitsIsLeft(): void
    {
        $this->sites->saveRules('a', new Rules(true));

        self::assertSame(0, $this->autopilot->run(self::NOW));
    }
}
