<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use Closure;
use Error;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\Entry;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Job;
use ThreadCare\Remote\Browser;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;

/** A run against a site that is made up here: its connector and its two pages. */
final class RunnerTest extends TestCase
{
    use TempDirectory;

    private Site $site;
    private SiteStore $sites;
    private RunStore $runs;
    private FakeSite $fake;
    private Runner $runner;
    private ActivityLog $activity;

    private string $directory;

    protected function setUp(): void
    {
        $directory = $this->directory = $this->tempDirectory();
        $this->sites = new SiteStore($directory);
        $this->runs = new RunStore($directory);
        $this->site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), NoBackup::NAME);
        $this->sites->save($this->site);
        $this->fake = new FakeSite();
        $this->activity = new ActivityLog($directory . '/activity.log');
        $this->runner = new Runner($this->sites, $this->runs, $this->fake, new SiteCheck($this->fake), new NoBackup(), $this->activity);
        (new Checker($this->sites, $this->fake))->check($this->site, 1000);
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testOneComponentAfterTheOther(): void
    {
        $run = $this->finish(['extension one', 'extension two']);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame([Item::DONE, Item::DONE], [$run->items[0]->state, $run->items[1]->state]);
        self::assertFalse($run->blocks());
        self::assertSame(['one', 'two'], $this->fake->updated);
    }

    public function testARunLeavesItsStartAndItsEndInTheActivity(): void
    {
        $run = $this->runner->create($this->site, ['extension one', 'extension two'], 2000, user: 'cli');
        $this->finish(['extension one', 'extension two'], false);

        $entries = array_reverse($this->activity->recent());
        self::assertSame(['run.start', 'run.done'], array_map(static fn (Entry $e): string => $e->event, $entries));
        self::assertSame(['cli', '-'], [$entries[0]->user, $entries[1]->user]);
        self::assertSame(['a', 'A'], [$entries[0]->site, $entries[0]->name]);
        self::assertSame($run->id, $entries[0]->run());
        self::assertSame(2, $entries[0]->values['items']);
        self::assertSame(2, $entries[1]->values['items']);
    }

    public function testARunByTheRulesIsSaidToBeTheirs(): void
    {
        $this->runner->create($this->site, ['extension one'], 2000, together: true);
        $this->finish([], false);
        $this->runner->create($this->site, ['extension two'], 2000, byRules: true);

        [$rules, , $together] = $this->activity->recent();
        self::assertSame(['rules', 'rules'], [$rules->user, $rules->values['by']]);
        self::assertSame(['admin', 'together'], [$together->user, $together->values['by']]);
    }

    public function testASiteThatBreaksLeavesTheFailureAndATickLeavesItsTrace(): void
    {
        $this->fake->breaks = 'one';
        $run = $this->finish(['extension one', 'extension two']);
        $this->runner->tick($this->site, $run->id, 3000, address: '203.0.113.9');

        $entries = array_reverse($this->activity->recent());
        self::assertSame(['run.start', 'run.failed', 'run.ticked'], array_map(static fn (Entry $e): string => $e->event, $entries));
        self::assertStringContainsString('PHP error', (string) $entries[1]->values['reason']);
        self::assertSame(['admin', '203.0.113.9'], [$entries[2]->user, $entries[2]->address]);
    }

    public function testARefusedRunSaysWhy(): void
    {
        $this->fake->front = [500, ''];
        $this->finish(['extension one']);

        $entry = $this->activity->recent()[0];
        self::assertSame('run.refused', $entry->event);
        self::assertNotSame('', $entry->values['reason']);
    }

    public function testAnImpossibleRunLeavesNothing(): void
    {
        try {
            $this->runner->create($this->site, ['extension nothing'], 2000);
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->activity->recent());
    }

    public function testASiteThatFailsToAnswerAndAnswersAgainIsTwoEventsAndNotMore(): void
    {
        $nothing = new class implements Transport {
            public function post(string $url, array $headers, string $body): array
            {
                return [200, 'nothing'];
            }
        };
        $good = new Checker($this->sites, $this->fake, $this->activity);
        $bad = new Checker($this->sites, $nothing, $this->activity);
        $good->check($this->site, 2000);
        $bad->check($this->site, 3000);
        $bad->check($this->site, 3100);
        $good->check($this->site, 4000);
        $good->check($this->site, 4100);

        $entries = array_reverse($this->activity->recent());
        self::assertSame(['read.failed', 'read.recovered'], array_map(static fn (Entry $e): string => $e->event, $entries));
        self::assertSame('A', $entries[0]->name);
    }

    public function testASiteThatFailsBeforeIsNotTouched(): void
    {
        $this->fake->front = [500, ''];
        $run = $this->finish(['extension one']);

        self::assertSame(Run::REFUSED, $run->state);
        self::assertSame([], $this->fake->updated);
        self::assertFalse($run->blocks());
    }

    public function testABrokenSiteStopsEverythingUntilTickedOff(): void
    {
        $this->fake->breaks = 'one';
        $run = $this->finish(['extension one', 'extension two']);

        self::assertSame(Run::FAILED, $run->state);
        self::assertSame([Item::FAILED, Item::SKIPPED], [$run->items[0]->state, $run->items[1]->state]);
        self::assertSame('due', $run->mail);
        self::assertStringContainsString('PHP error', implode(' ', $run->items[0]->messages));
        [$subject, $text] = FailureMail::compose($this->site, $run);
        self::assertSame('ThreadCare: an update failed', $subject);
        self::assertStringContainsString('one (extension): 1.0 -> 1.1: failed', $text);

        $this->fake->front = [200, 'fine'];
        try {
            $this->runner->create($this->site, ['extension two'], 3000);
            self::fail('a blocked site');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ticked off', $e->getMessage());
        }
        $this->runner->tick($this->site, $run->id, 3000);
        self::assertSame(Run::RUNNING, $this->runner->create($this->site, ['extension two'], 3000)->state);
    }

    public function testARunStoppedBeforeTheSiteIsTouchedChangesNothing(): void
    {
        $run = $this->runner->create($this->site, ['extension one', 'extension two'], 2000);
        $this->runner->advance($this->site, $run->id, 2001);
        $this->runner->stop($this->site, $run->id);
        $run = $this->finish([], false);

        self::assertSame(Run::REFUSED, $run->state);
        self::assertSame([Item::SKIPPED, Item::SKIPPED], [$run->items[0]->state, $run->items[1]->state]);
        self::assertSame([], $this->fake->updated);
        self::assertSame('', $run->mail);
        self::assertFalse($this->runs->stopRequested('a', $run->id));
    }

    public function testAStoppedRunStartsNothingFurther(): void
    {
        $run = $this->runner->create($this->site, ['extension one', 'extension two'], 2000);
        for ($i = 0; $i < 20 && $this->fake->updated === []; $i++) {
            $this->runner->advance($this->site, $run->id, 2001 + $i);
        }
        $this->runner->stop($this->site, $run->id);
        $run = $this->finish([], false);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame([Item::DONE, Item::SKIPPED], [$run->items[0]->state, $run->items[1]->state]);
        self::assertCount(1, $this->fake->updated);
    }

    public function testADownloadThatFailsIsNotTheEnd(): void
    {
        $this->fake->fails = ['one' => 'Package download failed.'];
        $run = $this->finish(['extension one', 'extension two']);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame([Item::SKIPPED, Item::DONE], [$run->items[0]->state, $run->items[1]->state]);
        self::assertSame(['extension one ' . $run->items[0]->to], $this->sites->refused($this->site->id));
    }

    public function testAnOfferWithoutAPackageIsAFailedDownload(): void
    {
        // what WordPress says, in English, for an offer without a package; a connector before 0.3.2 says no more
        $this->fake->fails = ['one' => 'Update package not available.'];
        $run = $this->finish(['extension one', 'extension two']);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame([Item::SKIPPED, Item::DONE], [$run->items[0]->state, $run->items[1]->state]);
    }

    public function testARuleRunLeavesWhatCannotBeHadAndByHandItIsTried(): void
    {
        $this->fake->without = ['one'];
        $this->runner->create($this->site, ['extension one', 'extension two'], 2000, byRules: true);
        $run = $this->finish([], false);

        self::assertSame([Item::SKIPPED, Item::DONE], [$run->items[0]->state, $run->items[1]->state]);

        $run = $this->finish(['extension one']);

        self::assertSame(Item::DONE, $run->items[0]->state);
        self::assertSame(['two', 'one'], $this->fake->updated);
    }

    public function testAnUpdaterThatReportsAnErrorIs(): void
    {
        $this->fake->fails = ['one' => 'Database error.'];

        self::assertSame(Run::FAILED, $this->finish(['extension one', 'extension two'])->state);
    }

    public function testAConnectorThatStaysSilentIsGivenUpAfterTenMinutes(): void
    {
        $this->fake->silent = true;
        $run = $this->toTheUpdate();
        foreach ([3000, 3001, 3002] as $now) {
            $run = $this->at($run, $now);
        }
        self::assertSame(Run::RUNNING, $run->state);
        self::assertTrue($run->unanswered());
        $run = $this->at($run, 3599);
        self::assertSame(Run::RUNNING, $run->state);

        $run = $this->at($run, 3600);

        self::assertSame(Run::FAILED, $run->state);
        self::assertStringContainsString('does not answer', $run->items[0]->messages[0]);
    }

    public function testTenMinutesOfSilenceAreNotEnoughWithoutThreeTries(): void
    {
        $this->fake->silent = true;
        $run = $this->at($this->toTheUpdate(), 3000);
        $run = $this->at($run, 3700);
        self::assertSame(Run::RUNNING, $run->state);

        self::assertSame(Run::FAILED, $this->at($run, 3701)->state);
    }

    public function testSilenceEndsAnHourAfterTheUpdateBeganAtTheLatest(): void
    {
        $this->fake->silent = true;
        $run = $this->at($this->toTheUpdate(), 3000);

        self::assertSame(Run::FAILED, $this->at($run, 6600)->state);
    }

    /** WordPress answers every request with 503 while it updates, the connector's too. */
    public function testASiteInMaintenanceIsAskedUntilItAnswers(): void
    {
        $this->fake->statuses = [504, 503, 503, 503];
        $run = $this->finish(['extension one']);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame(Item::DONE, $run->items[0]->state);
        self::assertSame(['one'], $this->fake->updated);
        self::assertFalse($run->unanswered());
    }

    public function testARunThatEndsInSilenceSaysWhatTheSiteShows(): void
    {
        $this->fake->statuses = array_fill(0, 10, 503);
        $run = $this->toTheUpdate();
        foreach ([3000, 3001, 3002, 3600] as $now) {
            $run = $this->at($run, $now);
        }

        self::assertSame(Run::FAILED, $run->state);
        self::assertStringContainsString('shows 1.1 as installed', $run->items[0]->messages[0]);
    }

    public function testWhatTheSiteDoesNotAllowIsNotAsked(): void
    {
        $this->fake->allows = 'report';
        $run = $this->finish(['extension one']);

        self::assertSame(Run::DONE, $run->state);
        self::assertSame(Item::SKIPPED, $run->items[0]->state);
        self::assertSame([], $this->fake->updated);
    }

    public function testWithoutAChosenBackupSourceThereIsNoRun(): void
    {
        $this->expectException(RuntimeException::class);
        $this->runner->create(new Site('a', 'A', $this->site->url, $this->site->secret), ['extension one'], 2000);
    }

    public function testAStepThatIsKilledIsGoneOnWithAndNotDoneTwice(): void
    {
        $this->fake->dies = true;
        $run = $this->runner->create($this->site, ['extension one'], 2000);
        $killed = false;
        for ($i = 0; $i < 20 && $run->state === Run::RUNNING; $i++) {
            try {
                $run = $this->runner->advance($this->site, $run->id, 2000 + $i) ?? $run;
            } catch (Error) {
                $killed = true;
                $run = $this->runs->find('a', $run->id) ?? $run;
            }
        }

        self::assertTrue($killed);
        self::assertSame(Run::DONE, $run->state);
        self::assertSame(Item::DONE, $run->items[0]->state);
        self::assertSame(['one'], $this->fake->updated);
    }

    /** A connector that notes a job only after its search for updates: the call is cut off meanwhile. */
    public function testAJobTheSiteDoesNotKnowYetIsAskedAboutAgain(): void
    {
        $this->fake->script = [504, 'unknown', 'running'];
        $run = $this->toTheUpdate();
        $run = $this->at($run, 3000);
        $run = $this->at($run, 3001);
        self::assertSame(Item::RUNNING, $run->items[0]->state);
        self::assertTrue($run->unanswered());
        $run = $this->at($run, 3006);
        self::assertSame(Item::RUNNING, $run->items[0]->state);
        self::assertFalse($run->unanswered());

        $run = $this->at($run, 3007);

        self::assertSame(Item::DONE, $run->items[0]->state);
        self::assertSame(['one'], $this->fake->updated);
    }

    public function testAJobThatStaysUnknownIsSettledByWhatTheSiteShowsAndChecked(): void
    {
        $this->fake->script = [504, ...array_fill(0, 10, 'unknown')];
        $run = $this->toTheUpdate();
        foreach ([3000, 3001, 3002] as $now) {
            $run = $this->at($run, $now);
        }
        // the site did the update all the same, and it broke the front page
        $this->fake->updated = ['one'];
        $this->fake->front = [500, ''];
        $run = $this->at($run, 3299);
        self::assertSame(Item::RUNNING, $run->items[0]->state);

        $run = $this->at($run, 3300);

        self::assertSame(Run::FAILED, $run->state);
        self::assertStringContainsString('check', $run->items[0]->messages[0]);
        self::assertSame('due', $run->mail);
    }

    public function testAJobThatStaysUnknownIsDoneWhereTheNewVersionIsAndTheSiteIsWell(): void
    {
        $this->fake->script = [504, ...array_fill(0, 10, 'unknown')];
        $run = $this->toTheUpdate();
        $run = $this->at($run, 3000);
        $this->fake->updated = ['one'];
        foreach ([3001, 3002, 3300] as $now) {
            $run = $this->at($run, $now);
        }

        self::assertSame(Item::DONE, $run->items[0]->state);
        self::assertStringContainsString('knows no such job', $run->items[0]->messages[0]);
    }

    public function testAJobThatStaysUnknownIsLeftOutWhereTheOldVersionStillIs(): void
    {
        $this->fake->script = [504, ...array_fill(0, 10, 'unknown')];
        $run = $this->toTheUpdate();
        foreach ([3000, 3001, 3002, 3300] as $now) {
            $run = $this->at($run, $now);
        }

        self::assertSame(Item::SKIPPED, $run->items[0]->state);
        self::assertStringContainsString('nothing was changed', $run->items[0]->messages[0]);
        self::assertSame(Run::DONE, $this->at($this->at($run, 3301), 3302)->state);
    }

    public function testARunTickedOffWhileItsMailIsSentStaysTickedOff(): void
    {
        $this->fake->breaks = 'one';
        $run = $this->finish(['extension one']);
        (new MailSettings('to@example.org', 'from@example.org'))->save($this->directory);
        // sending can take many seconds: a person ticks the run off meanwhile
        $mailer = new class (fn () => $this->runner->tick($this->site, $run->id, 5000)) implements Mailer {
            public function __construct(private readonly Closure $during)
            {
            }

            public function send(string $subject, string $text): void
            {
                ($this->during)();
            }
        };

        self::assertTrue((new FailureMail($this->directory, $this->runs, static fn (): Mailer => $mailer))->send($this->site, $run, 10));

        $kept = $this->runs->find('a', $run->id);
        self::assertSame(5000, $kept?->ticked);
        self::assertSame('sent', $kept->mail);
        self::assertNull($this->runs->blocking('a'));
    }

    public function testWhenARunEndsTheOldOnesGo(): void
    {
        for ($i = 0; $i < 150; $i++) {
            $old = new Run(sprintf('r%03d', $i), 'a', 'none', 100 + $i, []);
            $old->state = Run::DONE;
            $this->runs->save($old);
        }

        $run = $this->finish(['extension one']);

        $kept = (new RunStore($this->directory))->of('a');
        self::assertCount(100, $kept);
        self::assertSame($run->id, $kept[0]->id);
    }

    public function testAStartIsRefusedWhileSomebodyElseIsAtTheSite(): void
    {
        $refused = $this->runs->alone('a', function (): string {
            try {
                $this->runner->create($this->site, ['extension one'], 2000);
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }

            return 'started';
        });

        self::assertSame('An update of this site is running.', $refused);
        self::assertSame([], $this->runs->of('a'));
    }

    /** Four processes that start an update of one site at the same moment, round after round. */
    public function testStartsAtTheSameMomentMakeOneRun(): void
    {
        $workers = [];
        for ($i = 0; $i < 4; $i++) {
            $process = proc_open([PHP_BINARY, '-r', self::STARTER, dirname(__DIR__, 3) . '/vendor/autoload.php', $this->directory], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as [, $pipes]) {
            self::assertSame("ready\n", fgets($pipes[1]));
        }
        $open = [];
        for ($round = 0; $round < 50; $round++) {
            array_map(unlink(...), glob("$this->directory/runs/a/*.json") ?: []);
            foreach ($workers as [, $pipes]) {
                fwrite($pipes[0], "start\n");
            }
            foreach ($workers as [, $pipes]) {
                self::assertContains(fgets($pipes[1]), ["started\n", "An update of this site is running.\n"]);
            }
            $open[] = count((new RunStore($this->directory))->of('a'));
        }
        foreach ($workers as [$process, $pipes]) {
            fclose($pipes[0]);
            proc_close($process);
        }

        self::assertSame(array_fill(0, 50, 1), $open);
    }

    private const STARTER = <<<'PHP'
        require $argv[1];
        $data = $argv[2];
        $transport = new ThreadCare\Remote\StreamTransport(1);
        $sites = new ThreadCare\Site\SiteStore($data);
        $runner = new ThreadCare\Updating\Runner($sites, new ThreadCare\Updating\RunStore($data), $transport,
            new ThreadCare\Updating\SiteCheck($transport), new ThreadCare\Updating\NoBackup(), new ThreadCare\Activity\ActivityLog("$data/activity.log"));
        $site = $sites->find('a');
        echo "ready\n";
        while (fgets(STDIN) !== false) {
            try {
                $runner->create($site, ['extension one'], 2000);
                echo "started\n";
            } catch (RuntimeException $e) {
                echo $e->getMessage(), "\n";
            }
        }
        PHP;

    /** A run of the first extension, checked, read and backed up: the next step starts the update. */
    private function toTheUpdate(): Run
    {
        $run = $this->runner->create($this->site, ['extension one'], 2000);
        foreach ([2000, 2001, 2002] as $now) {
            $run = $this->at($run, $now);
        }
        self::assertSame('update', $run->step);

        return $run;
    }

    private function at(Run $run, int $now): Run
    {
        return $this->runner->advance($this->site, $run->id, $now) ?? $run;
    }

    /** @param list<string> $ids */
    private function finish(array $ids, bool $create = true): Run
    {
        $run = $create ? $this->runner->create($this->site, $ids, 2000) : $this->runs->blocking('a');
        self::assertNotNull($run);
        for ($i = 0; $i < 20 && $run->state === Run::RUNNING; $i++) {
            $next = $this->runner->advance($this->site, $run->id, 2000 + $i);
            self::assertNotNull($next);
            $run = $next;
        }
        self::assertEquals($run, $this->runs->find('a', $run->id), 'what is stored is what happened');

        return $run;
    }
}

/** A connector with two extensions that can be updated, and a front page. */
final class FakeSite implements Transport, Browser
{
    /** @var array{int, string} */
    public array $front = [200, 'fine'];
    public string $allows = 'small';
    public string $breaks = '';
    /** @var array<string, string> */
    public array $fails = [];
    /** @var list<string> offered, but the package cannot be had */
    public array $without = [];
    public bool $silent = false;
    /** @var list<int> what the next calls about a job get instead of their answer; the site does the job all the same */
    public array $statuses = [];
    /** @var list<int|'unknown'|'running'> what the next calls about a job get, while the site does nothing */
    public array $script = [];
    private ?Job $taken = null;
    /** how often the site was asked about a job */
    public int $asked = 0;
    /** Once: the site does the update, but ThreadCare is killed before it reads the answer. */
    public bool $dies = false;
    private ?Job $last = null;
    /** @var list<string> */
    public array $updated = [];

    public function get(string $url): array
    {
        return [$this->front[0], $this->front[1], ''];
    }

    public function post(string $url, array $headers, string $body): array
    {
        $call = Call::fromJson($body);
        if ($call === null || $call->name === Call::INVENTORY) {
            $components = [];
            foreach (['one', 'two'] as $id) {
                $done = in_array($id, $this->updated, true);
                $components[] = new Component('extension', $id, $id, $done ? '1.1' : '1.0', $done ? null : '1.1', true, !in_array($id, $this->without, true));
            }

            return [200, (new Inventory('0.2.0', 'joomla', '5.4.0', '8.3.0', -1, 0, $components, 1, [], null, $this->allows))->toJson()];
        }
        $this->asked++;
        if ($this->silent) {
            return [502, ''];
        }
        $this->taken = $call->job ?? $this->taken;
        $next = array_shift($this->script);
        if ($next === 'unknown') {
            // as the connectors answer a status of a job they do not have
            $job = new Job((string) ($call->jobId ?? $call->job?->id), 'extension', 'unknown', '', '');
            $job->say('This site knows no such job.');
            $job->end(Job::REFUSED, 1);

            return [200, $job->toJson()];
        }
        if ($next === 'running' && $this->taken !== null) {
            return [200, $this->taken->toJson()];
        }
        if (is_int($next)) {
            return [$next, ''];
        }
        if ($call->job === null && $this->last !== null) {
            return $this->answer($this->last);
        }
        $job = $call->job ?? $this->taken ?? new Job((string) $call->jobId, 'extension', 'x', '', '');
        if (isset($this->fails[$job->component])) {
            $job->say($this->fails[$job->component]);
            $job->end(Job::FAILED, 1, $job->from);
        } else {
            $this->updated[] = $job->component;
            if ($job->component === $this->breaks) {
                $this->front = [200, '<b>Fatal error</b>: boom in x on line <b>1</b>'];
            }
            $job->end(Job::DONE, 1, $job->to);
        }
        $this->last = $job;
        if ($this->dies) {
            $this->dies = false;
            throw new Error('killed');
        }

        return $this->answer($job);
    }

    /** @return array{int, string} */
    private function answer(Job $job): array
    {
        $status = array_shift($this->statuses);

        return $status === null ? [200, $job->toJson()] : [$status, ''];
    }
}
