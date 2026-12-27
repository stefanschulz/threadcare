<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

use Error;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;

require_once __DIR__ . '/RunnerTest.php';

/** A run with a backup by a ThreadSafe that is made up here. */
final class ThreadSafeRunTest extends TestCase
{
    use TempDirectory;

    private Site $site;
    private RunStore $runs;
    private FakeSite $fake;
    private Runner $runner;
    private FakeThreadSafe $api;

    protected function setUp(): void
    {
        $directory = $this->tempDirectory();
        $sites = new SiteStore($directory);
        $this->runs = new RunStore($directory);
        $this->site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), 'threadsafe:ts/shop');
        $sites->save($this->site);
        (new ConnectionStore($directory))->save(Connection::pair('ts', self::pairing()));
        $this->fake = new FakeSite();
        $this->api = new FakeThreadSafe();
        $this->runner = new Runner($sites, $this->runs, $this->fake, new SiteCheck($this->fake), new Backups($directory, $this->api));
        $sites->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.2.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'one', 'one', '1.0', '1.1', true),
        ], 1000, [], null, 'small')));
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheUpdateWaitsForTheBackup(): void
    {
        $this->api->answers = [['state' => 'queued', 'progress' => 'waiting for its turn'], FakeThreadSafe::DONE];
        $run = $this->steps($this->startRun(), 3);

        self::assertSame(Run::RUNNING, $run->state);
        self::assertSame('backup', $run->step);
        self::assertTrue($run->waitsForBackup());
        self::assertSame([], $this->fake->updated);

        $run = $this->steps($run, 1);
        self::assertSame('update', $run->step);
        self::assertStringContainsString('written and complete', $run->backup);
        self::assertStringContainsString('https://backup.example/profiles/shop/backups/shop_1', $run->backup);
        self::assertSame(["threadcare-$run->id"], $this->api->requestIds);
    }

    public function testABackupSourceThatStaysSilentIsGivenUpAfterTenMinutes(): void
    {
        $this->api->answers = [null];
        $run = $this->toTheBackup();
        foreach ([3000, 3001, 3002, 3599] as $now) {
            $run = $this->at($run, $now);
        }
        self::assertSame(Run::RUNNING, $run->state);

        self::assertNotSame(Run::RUNNING, $this->at($run, 3600)->state);
        self::assertSame([], $this->fake->updated);
    }

    public function testACallWithoutAnAnswerIsRepeatedWithTheSameId(): void
    {
        $this->api->answers = [null, FakeThreadSafe::DONE];
        $run = $this->steps($this->startRun(), 4);

        self::assertSame('update', $run->step);
        self::assertSame(["threadcare-$run->id", "threadcare-$run->id"], $this->api->requestIds);
    }

    public function testARefusalIsToldAndNothingIsUpdated(): void
    {
        $this->api->answers = [[409, 'unknown-profile', 'There is no such profile.']];
        $run = $this->steps($this->startRun(), 3);

        self::assertSame(Run::REFUSED, $run->state);
        self::assertSame('due', $run->mail);
        self::assertStringContainsString('There is no such profile.', implode(' ', $run->messages));
        self::assertSame([], $this->fake->updated);
    }

    public function testTheBackupOfAFailedUpdateIsHeldUntilTickedOff(): void
    {
        $this->fake->breaks = 'one';
        $this->api->answers = [FakeThreadSafe::DONE];
        $run = $this->steps($this->startRun(), 8);

        self::assertSame(Run::FAILED, $run->state);
        self::assertSame(['hold shop_1'], $this->api->held);
        $this->runner->tick($this->site, $run->id, 5000);
        self::assertSame(['hold shop_1', 'release shop_1'], $this->api->held);
    }

    public function testARunIsTickedOffWhereTheBackupCannotBeReleasedAndSaysSo(): void
    {
        $this->fake->breaks = 'one';
        $this->api->answers = [FakeThreadSafe::DONE];
        $run = $this->steps($this->startRun(), 8);
        $this->api->keeps = true;

        $this->runner->tick($this->site, $run->id, 5000);

        $kept = $this->runs->find($this->site->id, $run->id);
        self::assertSame(5000, $kept?->ticked);
        self::assertStringContainsString('The backup shop_1 is still held', implode(' ', $kept->messages));
    }

    /** A run can be old when its backup is asked for: the one behind the runs of other sites. */
    public function testTheTimeOfABackupCountsFromItsRequest(): void
    {
        $this->api->answers = [['state' => 'running', 'progress' => 'files']];
        $run = $this->at($this->toTheBackup(), 2000 + 3660);

        self::assertSame(Run::RUNNING, $run->state);
        self::assertSame('backup', $run->step);
        self::assertSame(5660, $run->backupAsked);
    }

    public function testAQueuedBackupWaitsSixHours(): void
    {
        $this->api->answers = [['state' => 'queued', 'progress' => 'waiting for its turn']];
        $run = $this->at($this->toTheBackup(), 3000);

        $run = $this->at($run, 3000 + 5 * 3600);
        self::assertSame(Run::RUNNING, $run->state);
        $run = $this->at($run, 3000 + 6 * 3600);
        self::assertSame(Run::RUNNING, $run->state);
        $run = $this->at($run, 3000 + 6 * 3600 + 1);
        self::assertSame(Run::REFUSED, $run->state);
        self::assertStringContainsString('took too long', implode(' ', $run->messages));
    }

    public function testARunningBackupHasAnHourHoweverLongItWasQueued(): void
    {
        $this->api->answers = [['state' => 'queued', 'progress' => 'waiting'], ['state' => 'running', 'progress' => 'files']];
        $run = $this->at($this->toTheBackup(), 3000);
        $began = 3000 + 4 * 3600;
        $run = $this->at($run, $began);

        $run = $this->at($run, $began + 3600);
        self::assertSame(Run::RUNNING, $run->state);
        $run = $this->at($run, $began + 3601);
        self::assertSame(Run::REFUSED, $run->state);
        self::assertStringContainsString('took too long', implode(' ', $run->messages));
    }

    public function testARunFromBeforeCountsFromTheNextCall(): void
    {
        $this->api->answers = [['state' => 'queued', 'progress' => 'waiting']];
        $run = $this->at($this->toTheBackup(), 3000);
        // as a version before this field wrote it
        $run->backupAsked = null;
        $this->runs->save($run);

        $later = 3000 + 7 * 3600;
        $run = $this->at($run, $later);

        self::assertSame(Run::RUNNING, $run->state);
        self::assertSame($later, $run->backupAsked);
    }

    public function testTheRequestIsNotedBeforeTheCall(): void
    {
        $run = $this->toTheBackup();
        $this->api->dies = true;
        try {
            $this->at($run, 3000);
            self::fail('the step was not killed');
        } catch (Error) {
        }

        self::assertSame(3000, $this->runs->find('a', $run->id)?->backupAsked);
    }

    public function testSomethingElseIsNoPairingString(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Connection::pair('x', 'ts1:abc');
    }

    private function startRun(): Run
    {
        return $this->runner->create($this->site, ['extension one'], 2000);
    }

    private function steps(Run $run, int $n): Run
    {
        for ($i = 0; $i < $n; $i++) {
            $run = $this->at($run, 2000 + $i);
        }

        return $run;
    }

    private function at(Run $run, int $now): Run
    {
        return $this->runner->advance($this->site, $run->id, $now) ?? $run;
    }

    /** Checked and read: the next step asks for the backup. */
    private function toTheBackup(): Run
    {
        $run = $this->steps($this->startRun(), 2);
        self::assertSame('backup', $run->step);

        return $run;
    }

    public static function pairing(): string
    {
        return 'tsc1:' . rtrim(strtr(base64_encode((string) json_encode([
            'v' => 1, 'url' => 'https://backup.example/', 'client' => 'threadcare', 'secret' => str_repeat('a', 64), 'fp' => '0123456789abcdef',
        ])), '+/', '-_'), '=');
    }
}

/** Answers as ThreadSafe's docs/API.md says, after checking the signature. */
final class FakeThreadSafe implements ApiTransport
{
    public const DONE = ['state' => 'done', 'backup' => ['name' => 'shop_1', 'time' => '2026-12-14T10:00:00Z', 'status' => 'ok', 'warnings' => 0,
        'encrypted' => false, 'page' => 'profiles/shop/backups/shop_1']];

    /** @var list<array<mixed>|null> a job, [status, error, message] or null for no usable answer */
    public array $answers = [];
    /** @var list<string> */
    public array $requestIds = [];
    /** @var list<string> */
    public array $held = [];
    /** ThreadCare is killed while it calls. */
    public bool $dies = false;
    /** A backup cannot be released. */
    public bool $keeps = false;

    public function call(string $method, string $url, array $headers, string $body = ''): array
    {
        if ($this->dies) {
            throw new Error('killed');
        }
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $signed = implode("\n", ['TS1', $method, $path, $headers['X-ThreadSafe-Time'], $headers['X-ThreadSafe-Nonce'], hash('sha256', $body)]);
        TestCase::assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', $signed, str_repeat('a', 64), true)), '+/', '-_'), '='), $headers['X-ThreadSafe-Signature']);
        $data = (array) json_decode($body, true);
        if (str_contains($url, 'api/hold') || str_contains($url, 'api/release')) {
            $this->held[] = (str_contains($url, 'api/hold') ? 'hold ' : 'release ') . $data['backup'];
            if ($this->keeps && str_contains($url, 'api/release')) {
                return [502, 'gateway'];
            }

            return [200, '{"api":1}'];
        }
        if (isset($data['requestId'])) {
            $this->requestIds[] = (string) $data['requestId'];
        }
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? null);
        if ($answer === null) {
            return [502, 'gateway'];
        }
        if (isset($answer[0])) {
            return [$answer[0], (string) json_encode(['api' => 1, 'error' => $answer[1], 'message' => $answer[2]])];
        }

        return [200, (string) json_encode(['api' => 1, 'job' => 'abc'] + $answer)];
    }
}
