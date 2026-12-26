<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Security\Entry;
use ThreadCare\Security\Ledger;
use ThreadCare\Security\Source;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Web\Request;
use ThreadCare\Web\VulnerabilityPage;

final class LedgerTest extends TestCase
{
    use TempDirectory;

    public function testAFindingIsKeptSetAsideAndOverOnceTheVersionIsNoLongerAffected(): void
    {
        $directory = $this->tempDirectory();
        $sites = new SiteStore($directory);
        $site = new Site('a', 'Example <site>', 'https://a.example/?threadcare=1', str_repeat('c', 64));
        $sites->save($site);
        $source = new class () implements Source {
            public function key(): string
            {
                return 'test';
            }

            public function name(): string
            {
                return 'Test source';
            }

            public function pause(): int
            {
                return 0;
            }

            public function system(): string
            {
                return 'joomla';
            }

            public function page(int $page, ?int $since): array
            {
                return ['entries' => [new Entry('A', 'CVE-2026-1', [['vendor' => 'example.org', 'name' => 'Example Forms extension for Joomla', 'versions' => '1.0-2.0']], 9.8, 1, 1, 'Something <bad>', 'https://example.org/A')], 'more' => false];
            }
        };
        (new Vulnerabilities($directory, [$source]))->refresh(1_800_000_000, 5);
        $ledger = new Ledger($directory, $sites, [$source]);
        $read = static function (string $version, int $at) use ($sites, $site): void {
            $component = new Component('extension', 'component::com_exampleforms:1', 'COM_EXAMPLEFORMS', $version, $version === '1.5' ? '2.1' : null, true);
            $sites->saveReading($site->id, new Reading($at, null, '', $at, new Inventory('1.0.0', 'joomla', '6.0.0', '8.4.0', -1, 0, [$component], null, [])));
        };

        $read('1.5', 100);
        $ledger->update(1000);
        self::assertSame([$site->id => 1], $ledger->counts());
        $page = new VulnerabilityPage($directory, $ledger, [$source], $sites, new Request(), 'token');
        $html = $page->render(1_800_000_000, '');
        self::assertStringContainsString('critical 9.8', $html);
        self::assertStringContainsString('update ready: 2.1', $html);
        self::assertStringContainsString('Source: <a href="https://example.org/A" rel="noreferrer">Test source</a>', $html);
        self::assertStringContainsString('Something &lt;bad&gt;', $html);
        self::assertStringContainsString('Example &lt;site&gt;', $html);
        self::assertStringContainsString('CVE-2026-1', $page->block());

        $ledger->hide($site->id, 'CVE-2026-1', true);
        self::assertSame([], $ledger->counts());
        self::assertSame('', $page->block());

        $ledger->hide($site->id, 'CVE-2026-1', false);
        $read('2.1', 200);
        $ledger->update(2000);
        self::assertSame([], $ledger->counts());
        self::assertSame(2000, $ledger->records()[0]['gone']);
        self::assertSame(1000, $ledger->records()[0]['first']);

        $read('2.1', 300);
        $ledger->update(2000 + 31 * 86400);
        self::assertSame([], $ledger->records());
    }
}
