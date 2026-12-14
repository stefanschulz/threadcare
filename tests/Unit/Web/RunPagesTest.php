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

        self::assertStringContainsString('<a href="#backup">', $pages->section($site));

        $section = $pages->section(new Site('a', 'A', $site->url, $site->secret, 'none'));
        self::assertStringContainsString('value="extension small"> ', $section);
        self::assertStringContainsString('value="extension big" disabled', $section);
        self::assertStringContainsString('Small &lt;b&gt;', $section);
        self::assertSame('', $pages->history($site));
        self::assertSame('not chosen · <a href="#backup">change</a>', $pages->backupSummary($site));

        (new ConnectionStore($directory))->save(new Connection('ts', 'https://b.example/', 'c', 's', 'f', [
            ['id' => 'path', 'name' => 'P', 'site' => '//srv/site'],
            ['id' => 'other', 'name' => 'O', 'site' => 'https://other.example/'],
        ]));
        self::assertSame('', $pages->backupWarning($site->withBackup('threadsafe:ts/path')));
        self::assertStringContainsString('other.example', $pages->backupWarning($site->withBackup('threadsafe:ts/other')));
    }
}
