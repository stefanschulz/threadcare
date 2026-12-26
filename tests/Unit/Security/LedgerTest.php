<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Notifier;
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
use ThreadCare\Update\PhpReleases;
use ThreadCare\Web\Overview;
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

    /** The connector lists WordPress twice: with the update within its branch and with the newest release. */
    public function testWordPressItselfIsOneFindingWithTheSmallestUpdateThatEndsIt(): void
    {
        [$directory, $sites, $source, $read] = $this->wordPress('6.8-6.8.1');
        $ledger = new Ledger($directory, $sites, [$source]);

        $read('a', null, '6.9', 100);
        $ledger->update(1000);

        self::assertCount(1, $ledger->records());
        self::assertSame(['WordPress', 'wordpress-major', '6.9', true], [$ledger->records()[0]['name'], $ledger->records()[0]['component'], $ledger->records()[0]['offered'], $ledger->records()[0]['fixed']]);
        self::assertSame(['wordpress-major' => '6.9'], $ledger->fixes('a'));
        self::assertSame(['a' => 1], $ledger->counts());
        $html = (new VulnerabilityPage($directory, $ledger, [$source], $sites, new Request(), 'token'))->render(1_800_000_000, '');
        self::assertStringContainsString('update ready: 6.9', $html);
        self::assertStringNotContainsString('no update offered', $html);

        // then the branch gets a release that ends it too: the smaller step, the same finding
        $ledger->told($ledger->records());
        $read('a', '6.8.2', '6.9', 200);
        $ledger->update(2000);

        self::assertCount(1, $ledger->records());
        self::assertSame(['wordpress' => '6.8.2'], $ledger->fixes('a'));
        self::assertSame(1000, $ledger->records()[0]['first']);
        self::assertTrue($ledger->records()[0]['told'] ?? false);
        self::assertNull($ledger->records()[0]['gone']);

        // another site where only the new release ends it stands in the same row of the list
        $read('b', null, '6.9', 300);
        $ledger->update(3000);
        $html = (new VulnerabilityPage($directory, $ledger, [$source], $sites, new Request(), 'token'))->render(1_800_000_000, '');
        self::assertSame(1, substr_count($html, '<strong>WordPress</strong>'));
    }

    public function testTheTwoCoreFindingsKeptBeforeBecomeOneAndNothingIsSaidToBeGone(): void
    {
        [$directory, $sites, $source, $read] = $this->wordPress('6.8-6.8.1');
        $read('a', null, '6.9', 100);
        $old = static fn (string $component, bool $hidden, int $first): array => [
            'site' => 'a', 'finding' => 'CVE-2026-2', 'component' => $component, 'name' => 'WordPress', 'installed' => '6.8.1', 'offered' => null,
            'versions' => '6.8-6.8.1', 'score' => 7.5, 'title' => 'Core flaw', 'links' => [], 'sure' => true, 'fixed' => false,
            'first' => $first, 'published' => 1, 'gone' => null, 'hidden' => $hidden, 'told' => true,
        ];
        file_put_contents("$directory/security.json", json_encode(['records' => [$old('wordpress', false, 700), $old('wordpress-major', true, 800)]]));
        $ledger = new Ledger($directory, $sites, [$source]);

        $ledger->update(1000);

        self::assertCount(1, $ledger->records());
        $record = $ledger->records()[0];
        self::assertSame([null, true, 700, true], [$record['gone'], $record['hidden'], $record['first'], $record['told'] ?? false]);
    }

    public function testWithNoSourceChosenWhatIsKnownStaysAsItWasAndSaysSince(): void
    {
        [$directory, $sites, $source, $read] = $this->wordPress('6.8-6.8.1');
        $read('a', null, '6.9', 100);
        $read('b', null, '6.9', 100);
        $ledger = new Ledger($directory, $sites, [$source]);
        $ledger->update(1000);
        $known = $ledger->records();
        self::assertNull($ledger->frozenAt());

        // nothing is chosen any more, one site is removed, and weeks go by with the other one read
        $without = new Ledger($directory, $sites, []);
        $sites->remove('b');
        $read('a', null, null, 200, '6.9');
        $without->update(2000);
        $without->update(2000 + 40 * 86400);

        self::assertSame([$known[0]], $without->records());
        self::assertSame(['a' => 1], $without->counts());
        self::assertSame(1_800_000_000, $without->frozenAt());
        $page = new VulnerabilityPage($directory, $without, [], $sites, new Request(), 'token');
        self::assertStringContainsString('What is listed stands as on 2027-01-15', $page->render(1_800_000_000, ''));
        $site = $sites->find('a');
        self::assertNotNull($site);
        $tile = (new Overview($sites, new PhpReleases($directory), 'token', vulnerable: $without->counts(), ledger: $without))->detail($site, 200);
        self::assertStringContainsString('1 known vulnerability, as of 2027-01-15', $tile);
        [, $summary] = (new Notifier($directory, $sites, Notifier::mailer(...), null, $without))->summary(200);
        self::assertStringContainsString('1 known vulnerability (as of 2027-01-15)', $summary);

        // chosen again, it goes on with what is installed now
        $ledger->update(3000);
        self::assertSame([], $ledger->counts());
        self::assertSame(3000, $ledger->records()[0]['gone']);
    }

    /**
     * Sites with WordPress 6.8.1 and a source that knows one vulnerability of it.
     *
     * @return array{string, SiteStore, Source, \Closure(string, ?string, ?string, int, string=): void} the last one reads a site with what it offers
     */
    private function wordPress(string $versions): array
    {
        $directory = $this->tempDirectory();
        $sites = new SiteStore($directory);
        $source = new class ($versions) implements Source {
            public function __construct(private readonly string $versions)
            {
            }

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
                return 'wordpress';
            }

            public function page(int $page, ?int $since): array
            {
                return ['entries' => [new Entry('A', 'CVE-2026-2', [['vendor' => 'WordPress Foundation', 'name' => 'WordPress', 'versions' => $this->versions]], 7.5, 1, 1, 'Core flaw', 'https://example.org/A')], 'more' => false];
            }
        };
        (new Vulnerabilities($directory, [$source]))->refresh(1_800_000_000, 5);
        $read = static function (string $id, ?string $minor, ?string $major, int $at, string $installed = '6.8.1') use ($sites): void {
            $sites->save(new Site($id, "Site $id", "https://$id.example/?threadcare=1", str_repeat('c', 64)));
            $components = [new Component('core', 'wordpress', 'WordPress', $installed, $minor, true)];
            if ($major !== null) {
                $components[] = new Component('core', 'wordpress-major', 'WordPress (new release)', $installed, $major, true);
            }
            $sites->saveReading($id, new Reading($at, null, '', $at, new Inventory('1.0.0', 'wordpress', $installed, '8.4.0', -1, 0, $components, null, [])));
        };

        return [$directory, $sites, $source, $read];
    }
}
