<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Schedule;

use PHPUnit\Framework\TestCase;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Web\FrontController;
use ThreadCare\Web\Request;

final class RoundTest extends TestCase implements Transport
{
    private string $directory;
    private SiteStore $store;
    private float $now = 1_000_000.0;
    /** seconds one read takes */
    private float $takes = 0.0;
    /** @var list<string> */
    private array $read = [];
    /** @var list<int> */
    private array $timeouts = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tc-round-' . bin2hex(random_bytes(6));
        $this->store = new SiteStore($this->directory);
        foreach (['a', 'b', 'c'] as $id) {
            $this->store->save(new Site($id, $id, "https://$id.example/", str_repeat('c', 64)));
        }
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->directory . '/*/*') ?: [], glob($this->directory . '/*') ?: []) as $path) {
            is_dir($path) ?: unlink($path);
        }
        foreach (glob($this->directory . '/*') ?: [] as $sub) {
            rmdir($sub);
        }
        @rmdir($this->directory);
    }

    public function post(string $url, array $headers, string $body): array
    {
        $this->read[] = (string) parse_url($url, PHP_URL_HOST);
        $this->now += $this->takes;

        throw new ReadFailed(SiteState::Unreachable, 'No answer.');
    }

    public function testAllDueSitesAreReadAndAreNotDueAgainAtOnce(): void
    {
        self::assertSame(['done' => 3, 'left' => 0], $this->round(30));
        self::assertSame(['done' => 0, 'left' => 0], $this->round(30));
        // a failed site is tried again after an hour
        $this->now += Round::RETRY;
        self::assertSame(['done' => 3, 'left' => 0], $this->round(30));
    }

    public function testWhatDoesNotFitIsLeftForTheNextCall(): void
    {
        $this->takes = 3.0;

        self::assertSame(['done' => 1, 'left' => 2], $this->round(5));
        self::assertSame(['done' => 1, 'left' => 1], $this->round(5));
        self::assertSame(['done' => 1, 'left' => 0], $this->round(5));
        self::assertSame(['a.example', 'b.example', 'c.example'], $this->read);
        self::assertSame([4, 4, 4], $this->timeouts);
    }

    public function testTheAddressNeedsItsSecret(): void
    {
        $front = new FrontController($this->directory);
        $call = static fn (string $path, array $query = []): int => $front->handle(new Request('GET', $query, path: $path, maxExecutionTime: 5))->status;
        $wrong = '/cron/' . str_repeat('0', 64);
        self::assertSame(404, $call($wrong), 'no secret made yet');

        $path = (new Cron($this->directory))->path();
        self::assertStringStartsWith('/cron/', $path);
        self::assertSame(404, $call($wrong));
        self::assertSame(404, $call('/index.php', ['cron' => 'x']));
    }

    public function testReadAllReadsWhatIsNotDueAndGoesOnWhenPressedAgain(): void
    {
        $this->round(30);
        self::assertSame(['done' => 0, 'left' => 0], $this->round(30, true));
        $this->now += Round::JUST_READ;
        $this->takes = 3.0;

        self::assertSame(['done' => 1, 'left' => 2], $this->round(5, true));
        self::assertSame(['done' => 1, 'left' => 1], $this->round(5, true));
        self::assertSame(['done' => 1, 'left' => 0], $this->round(5, true));
    }

    /** @return array{done: int, left: int} */
    private function round(int $budget, bool $all = false): array
    {
        $transport = function (int $timeout): Transport {
            $this->timeouts[] = $timeout;

            return $this;
        };

        return (new Round($this->store, $transport, fn (): float => $this->now))->run($budget, $all);
    }
}
