<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use LogicException;
use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Mailer;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\Checker;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\Watcher;

require_once __DIR__ . '/ThreadSafeRunTest.php';

/** The cron call with several runs at once. */
final class WatcherTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testASiteThatDoesNotAnswerIsNotAskedAgainAtOnce(): void
    {
        $directory = $this->tempDirectory();
        $sites = new SiteStore($directory);
        $runs = new RunStore($directory);
        $fake = new FakeSite();
        $fake->silent = true;
        $runner = new Runner($sites, $runs, $fake, new SiteCheck($fake), new NoBackup());
        $now = time();
        $site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), NoBackup::NAME);
        $sites->save($site);
        (new Checker($sites, $fake))->check($site, $now);
        $id = $runner->create($site, ['extension one'], $now, together: true)->id;
        $mail = new FailureMail($directory, $runs, static fn (): Mailer => throw new LogicException('no mail is due'));

        (new Watcher($sites, $runs, $runner, $mail))->run(4, $now);

        self::assertSame(1, $fake->asked);
        self::assertSame(Run::RUNNING, $runs->find('a', $id)?->state);
    }

    public function testOneCallMovesAllRunsWhileTheFirstBackupStillRuns(): void
    {
        $directory = $this->tempDirectory();
        $sites = new SiteStore($directory);
        $runs = new RunStore($directory);
        (new ConnectionStore($directory))->save(Connection::pair('ts', ThreadSafeRunTest::pairing()));
        $fake = new FakeSite();
        $api = new FakeThreadSafe();
        $api->answers = [['state' => 'running', 'progress' => 'files']];
        $runner = new Runner($sites, $runs, $fake, new SiteCheck($fake), new Backups($directory, $api));
        $now = time();
        $ids = [];
        foreach (['a', 'b', 'c'] as $id) {
            $site = new Site($id, strtoupper($id), "https://$id.example/index.php?threadcare=1", str_repeat('c', 64), "threadsafe:ts/$id");
            $sites->save($site);
            $sites->saveReading($id, new Reading($now, null, '', $now, new Inventory('0.2.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
                new Component('extension', 'one', 'one', '1.0', '1.1', true),
            ], $now, [], null, 'small')));
            $ids[$id] = $runner->create($site, ['extension one'], $now, together: true)->id;
        }
        $mail = new FailureMail($directory, $runs, static fn (): Mailer => throw new LogicException('no mail is due'));

        (new Watcher($sites, $runs, $runner, $mail))->run(4, $now);

        foreach ($ids as $site => $id) {
            $run = $runs->find($site, $id);
            self::assertNotNull($run);
            self::assertSame(['backup', Run::RUNNING], [$run->step, $run->state], "site $site");
            self::assertNotSame('', $run->backup, "the backup of site $site is asked for");
        }
        self::assertCount(3, array_unique($api->requestIds));
    }
}
