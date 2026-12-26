<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\RunStore;
use ThreadCare\Web\Request;
use ThreadCare\Web\SchedulePage;

final class SchedulePageTest extends TestCase
{
    use TempDirectory;

    private string $directory;
    private SiteStore $store;

    protected function setUp(): void
    {
        $this->directory = $this->tempDirectory();
        $this->store = new SiteStore($this->directory);
        foreach (['a' => 'threadsafe:ts/x', 'b' => 'none'] as $id => $backup) {
            $this->store->save(new Site($id, strtoupper($id), "https://$id.example/index.php?threadcare=1", str_repeat('c', 64), $backup));
            $this->store->saveReading($id, new Reading(1000, null, '', 1000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
                new Component('extension', 'small', 'Small', '1.0', '1.1', true),
            ], 1000, [], null, 'everything')));
        }
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testTheScheduleSaysWhenWhatStartsAndWhatHoldsItBack(): void
    {
        self::assertStringContainsString('Tick the sites first.', $this->page([], 'POST', ['do' => 'on'])->apply()->text);
        $said = $this->page([], 'POST', ['do' => 'on', 's_a' => '1', 's_b' => '1'])->apply()->text;
        self::assertStringContainsString('Saved for 2 sites.', $said);
        self::assertStringContainsString('1 of them have no backup source', $said);
        // no waiting time: what is offered is taken in the next window
        $this->store->saveRules('a', new Rules(true, true, 0));

        $html = $this->page()->render(2000, '');
        self::assertStringContainsString('Times in UTC', $html);
        self::assertStringContainsString('<td>1970-01-01 02:00<small><a href="?page=site&amp;id=a" title="Change what A takes by itself">patches and minor, wait 0 d</a></small></td>', $html);
        self::assertStringContainsString('No backup source is set.', $html);
        self::assertStringContainsString('1 by itself', $html);
        self::assertStringContainsString('popovertarget="edit-window-all">Set one window</button>', $html);
        self::assertStringContainsString('<div popover id="edit-window-all"', $html);
        self::assertStringContainsString('<a href="?page=site&amp;id=a">A</a>', $html);
        self::assertStringContainsString('popovertarget="edit-w-a"', $html);
        self::assertStringContainsString('<div popover id="edit-w-a" class="editor"><h2>Window of A</h2>', $html);
        // the site that starts something comes first, the one held back last
        self::assertLessThan(strpos($html, 'No backup source'), strpos($html, '1970-01-01 02:00'));

        $named = $this->page(['sort' => 'name', 'dir' => 'desc'])->render(2000, '');
        self::assertLessThan(strpos($named, 'Select A'), strpos($named, 'Select B'));
    }

    public function testTheSwitchOfASiteTurnsItsRulesOnAndOff(): void
    {
        self::assertStringContainsString('aria-pressed="false"', $this->page()->render(2000, ''));
        self::assertSame('Automatic updates of A are on.', $this->page([], 'POST', ['toggle' => 'a'])->apply()->text);
        self::assertTrue($this->store->rules('a')->on);
        self::assertStringContainsString('aria-pressed="true"', $this->page()->render(2000, ''));
        self::assertStringContainsString('Nothing is updated by itself until a backup source', $this->page([], 'POST', ['toggle' => 'b'])->apply()->text);
        self::assertSame('Automatic updates of A are off.', $this->page([], 'POST', ['toggle' => 'a'])->apply()->text);
        self::assertFalse($this->store->rules('a')->on);
        self::assertSame('Nothing was done.', $this->page([], 'POST', ['toggle' => 'zz'])->apply()->text);
        // the pen stands right behind the times
        self::assertMatchesRegularExpression('#02:00 to 05:00 <button[^>]*class="pen"#', $this->page()->render(2000, ''));
    }

    public function testTheWindowOfSeveralSitesIsSetTogetherOrGivenUp(): void
    {
        self::assertStringContainsString('Not saved', $this->page([], 'POST', ['do' => 'window', 's_a' => '1', 'from' => '01:00', 'to' => '02:00'])->apply()->text);
        self::assertNull($this->daysOf('a'));

        $this->page([], 'POST', ['do' => 'window', 's_a' => '1', 's_b' => '1', 'd6' => '1', 'from' => '01:00', 'to' => '02:00'])->apply();
        self::assertSame([6], $this->daysOf('a'));
        self::assertSame([6], $this->daysOf('b'));
        self::assertStringContainsString('Sat 01:00 to 02:00', $this->page()->render(2000, ''));

        $this->page([], 'POST', ['do' => 'default', 's_a' => '1'])->apply();
        self::assertNull($this->daysOf('a'));
        self::assertNotNull($this->daysOf('b'));
        self::assertSame('Nothing was done.', $this->page([], 'POST', ['do' => 'other', 's_a' => '1'])->apply()->text);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     */
    private function page(array $query = [], string $method = 'GET', array $post = []): SchedulePage
    {
        return new SchedulePage(
            $this->store,
            new RunStore($this->directory),
            new TimingStore($this->directory),
            new Cron($this->directory),
            new Request($method, $query, $post),
            'token'
        );
    }

    /** @return list<int>|null */
    private function daysOf(string $id): ?array
    {
        return $this->store->rules($id)->window?->days;
    }
}
