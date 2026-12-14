<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Updating;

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
            $run = $this->runner->advance($this->site, $run->id, 2000 + $i) ?? $run;
        }

        return $run;
    }

    private static function pairing(): string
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

    public function call(string $method, string $url, array $headers, string $body = ''): array
    {
        $parts = parse_url($url);
        $path = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $signed = implode("\n", ['TS1', $method, $path, $headers['X-ThreadSafe-Time'], $headers['X-ThreadSafe-Nonce'], hash('sha256', $body)]);
        TestCase::assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', $signed, str_repeat('a', 64), true)), '+/', '-_'), '='), $headers['X-ThreadSafe-Signature']);
        $data = (array) json_decode($body, true);
        if (str_contains($url, 'api/hold') || str_contains($url, 'api/release')) {
            $this->held[] = (str_contains($url, 'api/hold') ? 'hold ' : 'release ') . $data['backup'];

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
