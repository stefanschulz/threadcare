<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use Closure;
use PHPUnit\Framework\TestCase;
use ThreadCare\Security\Entry;
use ThreadCare\Security\Source;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Tests\Support\TempDirectory;

final class VulnerabilitiesTest extends TestCase
{
    use TempDirectory;

    private const NOW = 1_800_000_000;

    public function testASourceIsReadInFullAndThenOnlyWhatChanged(): void
    {
        $source = new ListSource('one', [[self::entry('A', 'CVE-1')], [self::entry('B', 'CVE-2')]]);
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source]);

        $vulnerabilities->refresh(self::NOW, 5);
        self::assertSame(self::NOW, $vulnerabilities->readAt($source));
        self::assertCount(2, $vulnerabilities->findings('joomla', self::all()));

        $vulnerabilities->refresh(self::NOW + 3600, 5);
        self::assertCount(2, $source->asked, 'not due yet');

        $source->pages = [[self::entry('A', 'CVE-1', 9.0)]];
        $vulnerabilities->refresh(self::NOW + 6 * 3600, 5);
        self::assertSame([0, self::NOW - 86400], $source->asked[2]);
        self::assertCount(2, $vulnerabilities->findings('joomla', self::all()));
        $scores = [];
        foreach ($vulnerabilities->findings('joomla', self::all()) as $finding) {
            $scores[$finding->id] = $finding->score();
        }
        self::assertSame(9.0, $scores['CVE-1'], 'the new entry has replaced the old one');
    }

    public function testWhatWasFetchedStaysWhenTheSourceDoesNotAnswerAndTheReadGoesOnLater(): void
    {
        $source = new ListSource('one', [[self::entry('A', 'CVE-1')], null]);
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source]);

        $vulnerabilities->refresh(self::NOW, 5);
        self::assertSame(0, $vulnerabilities->readAt($source));
        self::assertCount(1, $vulnerabilities->findings('joomla', self::all()));

        $source->pages[1] = [self::entry('B', 'CVE-2')];
        $vulnerabilities->refresh(self::NOW + 60, 5);
        self::assertCount(2, $source->asked, 'not at once');
        $vulnerabilities->refresh(self::NOW + 300, 5);
        self::assertSame([1, null], $source->asked[2]);
        self::assertSame(self::NOW, $vulnerabilities->readAt($source), 'as old as the start of the read');
        self::assertCount(2, $vulnerabilities->findings('joomla', self::all()));
    }

    public function testAFullReadOnceAMonthRemovesWhatTheSourceHasWithdrawn(): void
    {
        $many = array_map(static fn (int $n): Entry => self::entry("E$n", "CVE-$n"), range(1, 30));
        $source = new ListSource('one', [$many]);
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source]);
        $vulnerabilities->refresh(self::NOW, 5);
        $month = self::NOW + 30 * 86400;

        // one is withdrawn: a read of the changes does not show that
        $source->pages = [array_slice($many, 1, 14), array_slice($many, 15)];
        $vulnerabilities->refresh($month - 7 * 3600, 5);
        self::assertCount(30, $vulnerabilities->findings('joomla', self::all()));

        // a full read that is broken off removes nothing
        $source->pages = [array_slice($many, 1, 14), null];
        $vulnerabilities->refresh($month, 5);
        self::assertCount(30, $vulnerabilities->findings('joomla', self::all()));

        $source->pages[1] = array_slice($many, 15);
        $vulnerabilities->refresh($month + 300, 5);
        self::assertSame([1, null], $source->asked[count($source->asked) - 1]);
        self::assertCount(29, $vulnerabilities->findings('joomla', self::all()));

        // most of it missing is taken as the source's fault
        $source->pages = [[$many[1]]];
        $vulnerabilities->refresh($month + 31 * 86400, 5);
        self::assertCount(29, $vulnerabilities->findings('joomla', self::all()));
    }

    public function testWhatIsWorthALineInTheActivity(): void
    {
        $source = new ListSource('one', [[self::entry('A', 'CVE-1')]]);
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source]);

        self::assertSame([['event' => 'vulnerabilities.read', 'data' => ['source' => 'one', 'entries' => 1, 'removed' => 0]]], $vulnerabilities->refresh(self::NOW, 5));
        self::assertSame([], $vulnerabilities->refresh(self::NOW + 6 * 3600, 5), 'a read of the changes says nothing');

        $source->pages = [null];
        self::assertSame([], $vulnerabilities->refresh(self::NOW + 12 * 3600, 5));
        self::assertSame(self::NOW + 12 * 3600, $vulnerabilities->status($source)['down']);
        self::assertSame([['event' => 'vulnerabilities.failed', 'data' => ['source' => 'one']]], $vulnerabilities->refresh(self::NOW + 36 * 3600, 5));
        self::assertSame([], $vulnerabilities->refresh(self::NOW + 38 * 3600, 5), 'told once');
    }

    public function testAServiceThatWantsAPauseIsNotAskedFaster(): void
    {
        $source = new ListSource('one', [[self::entry('A', 'CVE-1')], [self::entry('B', 'CVE-2')], [self::entry('C', 'CVE-3')]]);
        $source->pause = 6;
        $time = 0.0;
        $waited = [];
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$source], static function () use (&$time): float {
            return $time;
        }, static function (float $seconds) use (&$time, &$waited): void {
            $waited[] = $seconds;
            $time += $seconds;
        });

        $vulnerabilities->refresh(self::NOW, 10);

        self::assertSame([6.0], $waited, 'the third page would not fit into the time');
        self::assertCount(2, $source->asked);
    }

    public function testSeveralSourcesGiveOneFindingForOneCveAndNameThemselves(): void
    {
        $one = new ListSource('one', [[self::entry('A', 'CVE-1', 5.0), self::entry('C', null)]]);
        $two = new ListSource('two', [[self::entry('B', 'CVE-1', 7.5)]]);
        $vulnerabilities = new Vulnerabilities($this->tempDirectory(), [$one, $two]);
        $vulnerabilities->refresh(self::NOW, 5);

        $findings = $vulnerabilities->findings('joomla', self::all());

        self::assertSame(['CVE-1', 'C'], array_map(static fn ($f): string => $f->id, $findings));
        self::assertSame(['one', 'two'], $findings[0]->sources());
        self::assertSame(7.5, $findings[0]->score());
        self::assertSame([], $vulnerabilities->findings('wordpress', self::all()));
    }

    private static function all(): Closure
    {
        return static fn (Entry $entry): bool => true;
    }

    private static function entry(string $id, ?string $cve, ?float $score = null): Entry
    {
        return new Entry($id, $cve, [['vendor' => 'example.org', 'name' => 'Example', 'versions' => '1.0-2.0']], $score, self::NOW, self::NOW, 'title', 'https://example.org/');
    }
}

final class ListSource implements Source
{
    public int $pause = 0;

    public function pause(): int
    {
        return $this->pause;
    }

    /** @var list<array{int, int|null}> */
    public array $asked = [];

    /** @param array<int, list<Entry>|null> $pages */
    public function __construct(private readonly string $key, public array $pages)
    {
    }

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return $this->key;
    }

    public function system(): string
    {
        return 'joomla';
    }

    public function page(int $page, ?int $since): ?array
    {
        $this->asked[] = [$page, $since];
        $entries = $this->pages[$page] ?? null;

        return $entries === null ? null : ['entries' => $entries, 'more' => $page + 1 < count($this->pages)];
    }
}
