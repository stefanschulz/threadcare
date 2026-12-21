<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Activity;

use PHPUnit\Framework\TestCase;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\Entry;

final class ActivityLogTest extends TestCase
{
    private string $dir;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-activity-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->dir);
    }

    private function log(int $max = 2097152): ActivityLog
    {
        return new ActivityLog($this->dir . '/activity.log', $max, fn (): int => $this->now);
    }

    public function testAnEntryIsReadBackNewestFirst(): void
    {
        $log = $this->log();
        $log->record('site.add', 'admin', '203.0.113.9', ['site' => 'blog', 'name' => 'The blog']);
        ++$this->now;
        $log->record('run.start', 'rules', '', ['site' => 'blog', 'name' => 'The blog', 'run' => 'r1', 'items' => 2, 'by' => 'rules']);

        $entries = $log->recent();

        self::assertSame(['run.start', 'site.add'], array_map(static fn (Entry $e): string => $e->event, $entries));
        self::assertSame('rules', $entries[0]->user);
        self::assertSame('blog', $entries[0]->site);
        self::assertSame('The blog', $entries[0]->name);
        self::assertSame('r1', $entries[0]->run());
        self::assertSame(['run' => 'r1', 'items' => 2, 'by' => 'rules'], $entries[0]->values);
        self::assertSame($this->now, $entries[0]->time);
        self::assertSame('203.0.113.9', $entries[1]->address);
    }

    public function testNoSecretIsWrittenWhateverTheCallerPasses(): void
    {
        $this->log()->record('passkey.add', 'admin', '', ['device' => 'Phone', 'password' => 'hunter2', 'passkey' => 'x', 'cron-secret' => 's', 'X-Token' => 't', 'cookie' => 'c', 'hash' => 'h']);

        $raw = (string) file_get_contents($this->dir . '/activity.log');

        self::assertStringContainsString('Phone', $raw);
        foreach (['hunter2', '"passkey"', 'cron-secret', 'X-Token', 'cookie', 'hash'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
    }

    public function testValuesAreSingleShortAndOnOneLine(): void
    {
        $this->log()->record("run.failed", 'admin', 'not an address', ['reason' => "line one\nline two " . str_repeat('ä', 500), 'list' => ['a'], 'object' => new \stdClass(), 'ok' => true]);

        $raw = (string) file_get_contents($this->dir . '/activity.log');
        $entry = $this->log()->recent()[0];

        self::assertSame(1, substr_count($raw, "\n"));
        self::assertStringStartsWith('line one line two ', (string) $entry->values['reason']);
        self::assertSame(200, mb_strlen((string) $entry->values['reason']));
        self::assertArrayNotHasKey('list', $entry->values);
        self::assertArrayNotHasKey('object', $entry->values);
        self::assertTrue($entry->values['ok']);
        self::assertMatchesRegularExpression('/^[0-9a-f:.?]+$/i', $entry->address);
        self::assertStringNotContainsString(' ', $entry->address);
    }

    public function testTheFileIsRotatedAtASizeAndTwoGenerationsAreKept(): void
    {
        $log = $this->log(300);
        for ($i = 1; $i <= 30; ++$i) {
            ++$this->now;
            $log->record('read.manual', 'admin', '', ['site' => 'blog', 'n' => $i]);
        }

        self::assertFileExists($this->dir . '/activity.log.1');
        self::assertFileExists($this->dir . '/activity.log.2');
        self::assertFileDoesNotExist($this->dir . '/activity.log.3');
        $entries = $log->recent(100);
        self::assertSame(30, $entries[0]->values['n']);
        self::assertLessThan(30, count($entries));
        $numbers = array_map(static fn (Entry $e): mixed => $e->values['n'], $entries);
        $sorted = $numbers;
        rsort($sorted);
        self::assertSame($sorted, $numbers, 'the older files follow the newer ones');
    }

    public function testRecentCanBeNarrowedToASiteAndAKind(): void
    {
        $log = $this->log();
        $log->record('site.add', 'admin', '', ['site' => 'a']);
        $log->record('run.done', 'cron', '', ['site' => 'a']);
        $log->record('run.done', 'cron', '', ['site' => 'b']);
        $log->record('login', 'admin');

        self::assertCount(2, $log->recent(50, 'a'));
        self::assertCount(2, $log->recent(50, null, Entry::UPDATES));
        self::assertCount(1, $log->recent(50, 'a', Entry::UPDATES));
        self::assertCount(1, $log->recent(50, null, Entry::LOGIN));
        self::assertCount(1, $log->recent(1));
    }

    public function testADamagedLineIsSkipped(): void
    {
        $log = $this->log();
        $log->record('login', 'admin');
        file_put_contents($this->dir . '/activity.log', "not json\n{\"event\":\"x\"}\n[1,2]\n", FILE_APPEND);
        $log->record('logout', 'admin');

        self::assertSame(['logout', 'login'], array_map(static fn (Entry $e): string => $e->event, $log->recent()));
    }

    public function testALimitedKindIsWrittenFirstAndThenOnlyCounted(): void
    {
        $log = $this->log();
        for ($i = 0; $i < 5; ++$i) {
            $log->recordLimited('passkey', 2, 'passkey.failed', '-', '203.0.113.9', ['reason' => 'bad']);
        }

        $events = array_map(static fn (Entry $e): string => $e->event, $log->recent());
        self::assertSame(['activity.limited', 'passkey.failed', 'passkey.failed'], $events);

        $this->now += 3601;
        $log->recordLimited('passkey', 2, 'passkey.failed');
        $first = $log->recent(1)[0];
        self::assertSame(3, $first->values['notWritten']);
    }

    public function testAWriteThatFailsDoesNotStopTheAction(): void
    {
        $blocked = $this->dir . '/blocked';
        mkdir($this->dir);
        file_put_contents($blocked, 'a file where the directory should be');
        $log = new ActivityLog($blocked . '/activity.log', 1000, fn (): int => $this->now);

        $log->record('login', 'admin');
        $log->recordLimited('x', 1, 'login.failed');

        self::assertSame([], $log->recent());
        unlink($blocked);
    }

    public function testThereIsNoLogYet(): void
    {
        self::assertSame([], $this->log()->recent());
    }
}
