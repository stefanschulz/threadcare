<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Notifier;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Rules\Mode;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Web\Request;
use ThreadCare\Web\RunPages;

final class RunPagesTest extends TestCase
{
    use TempDirectory;

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testNothingCanBeChosenWithoutABackupChoiceOrAgainstTheSitesLimit(): void
    {
        $directory = $this->tempDirectory();
        $store = new SiteStore($directory);
        $site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64));
        $store->save($site);
        $store->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.2.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'small', 'Small <b>', '1.0', '1.1', true),
            new Component('extension', 'big', 'Big', '1.0', '2.0', true),
        ], 1000, [], null, 'small')));
        $pages = new RunPages($store, new RunStore($directory), $directory, static fn (int $t): StreamTransport => new StreamTransport($t), Notifier::mailer(...), new Request(), 'token');

        self::assertStringContainsString('Choose one on the site’s page', $pages->section($site));

        $section = $pages->section(new Site('a', 'A', $site->url, $site->secret, 'none'));
        self::assertStringContainsString('value="extension small"> ', $section);
        self::assertStringContainsString('value="extension big" disabled', $section);
        self::assertStringContainsString('Small &lt;b&gt;', $section);
        self::assertSame('', $pages->history($site));
        self::assertStringContainsString('<dd>not chosen ', $pages->settings($site));

        (new ConnectionStore($directory))->save(new Connection('ts', 'https://b.example/', 'c', 's', 'f', [
            ['id' => 'path', 'name' => 'P', 'site' => '//srv/site'],
            ['id' => 'other', 'name' => 'O', 'site' => 'https://other.example/'],
        ]));
        self::assertSame('', $pages->backupWarning($site->withBackup('threadsafe:ts/path')));
        self::assertStringContainsString('other.example', $pages->backupWarning($site->withBackup('threadsafe:ts/other')));
    }

    public function testAConfirmationStartsOnlyTheVersionsItShowed(): void
    {
        $directory = $this->tempDirectory();
        $store = new SiteStore($directory);
        $site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), 'none');
        $store->save($site);
        $offer = static fn (string $small) => $store->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'small', 'Small', '1.0', $small, true),
        ], 1000, [], null, 'everything')));
        $offer('1.1');
        $runs = new RunStore($directory);
        $pages = static fn (array $post): RunPages => new RunPages($store, $runs, $directory, static fn (int $t): StreamTransport => new StreamTransport($t), Notifier::mailer(...), new Request('POST', [], $post), 'token');

        $session = [];
        $confirm = $pages(['c0' => 'extension small'])->handle('confirm', $site, $session);
        self::assertStringContainsString('name="c0" value="extension small 1.1"', $confirm->body ?? '');

        // the site is read again before "Update now"
        $offer('2.0');
        $pages(['c0' => 'extension small 1.1'])->handle('start', $site, $session);

        self::assertSame([], $runs->of('a'));
        self::assertStringContainsString('Small was confirmed as 1.1 and is now offered as 2.0', $session['flash']['text'] ?? '');

        // confirmed anew, it starts
        $pages(['c0' => 'extension small 2.0'])->handle('start', $site, $session);
        self::assertSame('2.0', (new RunStore($directory))->of('a')[0]->items[0]->to);
    }

    public function testTheRulesAreSetAndSayWhatTheyWillDo(): void
    {
        $directory = $this->tempDirectory();
        $store = new SiteStore($directory);
        $site = new Site('a', 'A', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64), 'threadsafe:ts/x');
        $store->save($site);
        $store->saveReading('a', new Reading(1000, null, '', 1000, new Inventory('0.3.0', 'joomla', '5.4.0', '8.3.0', -1, 0, [
            new Component('extension', 'small', 'Small', '1.0', '1.1', true),
            new Component('extension', 'big', 'Big', '1.0', '2.0', true),
        ], 1000, [], null, 'everything')));
        $pages = static fn (array $post): RunPages => new RunPages($store, new RunStore($directory), $directory, static fn (int $t): StreamTransport => new StreamTransport($t), Notifier::mailer(...), new Request('POST', [], $post), 'token');

        self::assertStringContainsString('by hand: automatic updates are off', $pages([])->rulesTile($site, 2000));
        self::assertStringContainsString('Saved', $pages(['on' => '1', 'minor' => '1', 'wait' => '3'])->saveRules($site, 'rules')->text);
        self::assertStringContainsString('Not saved', $pages(['wait' => 'x'])->saveRules($site, 'rules')->text);
        self::assertStringContainsString('Not saved', $pages(['own' => '1', 'from' => '01:00', 'to' => '02:00'])->saveRules($site, 'window')->text);
        self::assertStringContainsString('Saved', $pages(['own' => '1', 'd6' => '1', 'from' => '01:00', 'to' => '02:00'])->saveRules($site, 'window')->text);

        $tile = $pages([])->rulesTile($site, 2000);
        self::assertStringContainsString('waits, taken from 1970-01-10 01:00', $tile);
        self::assertStringContainsString('by hand: major', $tile);
        self::assertStringContainsString('Sat 01:00 to 02:00', $pages([])->settings($site));

        $session = [];
        $pages(['k0' => 'extension small', 'm0' => 'never', 'k1' => 'extension big', 'm1' => ''])->handle('rules', $site, $session);
        self::assertSame(['extension small' => Mode::Never], $store->rules('a')->components);
        self::assertSame([6], $store->rules('a')->window?->days);
    }
}
