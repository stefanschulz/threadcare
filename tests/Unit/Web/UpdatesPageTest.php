<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Notifier;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;
use ThreadCare\Web\Request;
use ThreadCare\Web\RunPages;
use ThreadCare\Web\UpdatesPage;

final class UpdatesPageTest extends TestCase
{
    use TempDirectory;

    private string $directory;
    private SiteStore $store;

    protected function setUp(): void
    {
        $this->directory = $this->tempDirectory();
        $this->store = new SiteStore($this->directory);
        // a: may be updated; b: a run is going; c: no backup chosen; d: nothing pending
        foreach (['a' => 'none', 'b' => 'none', 'c' => '', 'd' => 'none'] as $id => $backup) {
            $this->store->save(new Site($id, "Site $id", "https://$id.example/index.php?threadcare=1", str_repeat('c', 64), $backup));
            $this->store->saveReading($id, new Reading(1000, null, '', 1000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, $id === 'd' ? [] : [
                new Component('extension', 'patch', 'Patch', '1.0.0', '1.0.1', true),
                new Component('extension', 'small', 'Small', '1.0', '1.1', true),
                new Component('extension', 'big', 'Big', '1.0', '2.0', true),
            ], 1000, [], null, 'small')));
        }
        $run = new Run('r1', 'b', 'none', 1000, [new Item('extension', 'patch', '1.0.0', '1.0.1')]);
        (new RunStore($this->directory))->save($run);
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testEverySiteWithAPendingUpdateIsListedAndOnlyWhatMayBeChosenHasABox(): void
    {
        $html = $this->page()->render('');

        self::assertStringNotContainsString('Site d', $html);
        // the site that is held comes first
        self::assertLessThan(strpos($html, 'Site a'), strpos($html, 'Site b'));
        self::assertStringContainsString('An update of this site is running: 0 of 1 components done.', $html);
        self::assertStringContainsString('No backup source is chosen.', $html);
        // a: patch and minor, but not the major update; nothing for b and c
        self::assertSame(2, substr_count($html, 'type="checkbox" name="u'));
        self::assertStringContainsString('The site does not allow this update.', $html);
        self::assertStringContainsString('value="a|extension patch"', $html);
        self::assertStringNotContainsString('value="b|', $html);
        self::assertStringNotContainsString('value="c|', $html);
    }

    public function testTheQuickChoicesTickByKindAndNeverAMajorUpdate(): void
    {
        self::assertSame(1, substr_count($this->page(['pick' => 'patch'])->render(''), ' checked>'));
        $minor = $this->page(['pick' => 'minor'])->render('');
        self::assertSame(2, substr_count($minor, ' checked>'));
        self::assertStringNotContainsString('value="a|extension big" checked', $minor);
        self::assertSame(0, substr_count($this->page(['pick' => 'none'])->render(''), ' checked>'));
        // a stray Enter keeps the ticks
        self::assertSame(1, substr_count($this->page(['pick' => 'keep', 'u0' => 'a|extension small'])->render(''), ' checked>'));
        self::assertSame(1, substr_count($this->page(['u0' => 'a|extension small'])->render(''), ' checked>'));
    }

    public function testTheReviewNamesWhatIsStartedAndRefusesWhatCannotBe(): void
    {
        [$body, $status] = $this->page(['u0' => 'a|extension small', 'u1' => 'a|extension big', 'u2' => 'b|extension patch', 'u3' => 'x|y z'])->review();
        self::assertSame(200, $status);
        self::assertStringContainsString('action="?page=startall"', $body);
        self::assertStringContainsString('Site a', $body);
        self::assertStringContainsString('name="u0" value="a|extension small 1.1"', $body);
        self::assertStringNotContainsString('extension big', $body);
        self::assertStringNotContainsString('Site b', $body);
        self::assertSame(1, substr_count($body, 'name="u'));

        [$body, $status] = $this->page(['u0' => 'a|extension big', 'u1' => 'b|extension patch'])->review();
        self::assertSame(400, $status);
        self::assertStringContainsString('Nothing is selected.', $body);
        self::assertSame(400, $this->page()->review()[1]);
    }

    public function testOneRunIsStartedForEverySiteThatHasSomethingChosenAndTheOthersAreNamed(): void
    {
        $said = $this->page(['u0' => 'a|extension patch 1.0.1', 'u1' => 'a|extension big 2.0', 'u2' => 'b|extension patch 1.0.1', 'u3' => 'c|extension patch 1.0.1'])->start()->text;

        self::assertStringContainsString('1 run was started.', $said);
        // b is running already, c has no backup choice: named, and nothing is started for them
        self::assertStringContainsString('Site b: nothing of what was chosen can be updated any more.', $said);
        self::assertStringContainsString('Site c: nothing of what was chosen can be updated any more.', $said);
        $runs = (new RunStore($this->directory))->of('a');
        self::assertCount(1, $runs);
        self::assertTrue($runs[0]->together);
        self::assertTrue($runs[0]->unattended());
        self::assertFalse($runs[0]->byRules);
        // the major update was not started: the site does not allow it
        self::assertSame(['patch'], array_map(static fn ($i): string => $i->id, $runs[0]->items));

        self::assertSame('Nothing was started.', $this->page([])->start()->text);
        // a second start finds the site busy
        self::assertStringContainsString('Site a: nothing of what was chosen', $this->page(['u0' => 'a|extension patch 1.0.1'])->start()->text);
        self::assertTrue($this->page()->running());
    }

    public function testASiteWhoseOfferChangedSinceTheReviewIsNamedAndNothingIsStartedForIt(): void
    {
        $this->store->save(new Site('e', 'Site e', 'https://e.example/index.php?threadcare=1', str_repeat('c', 64), 'none'));
        $this->offer('e', '1.1');
        // the site is read again between the review and "Update now": a major version now
        $this->offer('a', '2.0');

        $said = $this->page(['u0' => 'a|extension patch 1.0.1', 'u1' => 'a|extension small 1.1', 'u2' => 'e|extension small 1.1'])->start()->text;

        self::assertStringContainsString('1 run was started.', $said);
        self::assertStringContainsString('Site a: ', $said);
        self::assertStringContainsString('Small was confirmed as 1.1 and is now offered as 2.0', $said);
        self::assertSame([], (new RunStore($this->directory))->of('a'));
        self::assertSame('1.1', (new RunStore($this->directory))->of('e')[0]->items[0]->to);
    }

    private function offer(string $site, string $small): void
    {
        $this->store->saveReading($site, new Reading(2000, null, '', 2000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'patch', 'Patch', '1.0.0', '1.0.1', true),
            new Component('extension', 'small', 'Small', '1.0', $small, true),
        ], 2000, [], null, 'small')));
    }

    /** @param array<string, string> $post */
    private function page(array $post = []): UpdatesPage
    {
        $request = new Request('POST', [], $post);
        $runs = new RunStore($this->directory);
        $pages = new RunPages($this->store, $runs, $this->directory, static fn (int $t): StreamTransport => new StreamTransport($t), Notifier::mailer(...), $request, 'token');

        return new UpdatesPage($this->store, $runs, $pages, $request, 'token');
    }
}
