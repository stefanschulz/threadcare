<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Mail;

use ThreadCare\Protocol\Component;
use ThreadCare\Security\Entry;
use ThreadCare\Security\Ledger;
use ThreadCare\Security\Source;
use ThreadCare\Security\Vulnerabilities;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Mail\SmtpMailer;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

final class MailTest extends TestCase implements Mailer
{
    use TempDirectory;

    private const NOW = 2_000_000;

    private string $data;
    private SiteStore $store;
    /** @var list<array{string, string}> */
    private array $sent = [];
    private bool $broken = false;

    protected function setUp(): void
    {
        $this->data = $this->tempDirectory();
        $this->store = new SiteStore($this->data);
        (new MailSettings('to@example.org', 'from@example.org', summary: 'daily'))->save($this->data);
        $this->store->save(new Site('a', "Site\nA", 'https://a.example/', str_repeat('c', 64)));
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function send(string $subject, string $text): void
    {
        if ($this->broken) {
            throw new MailFailed('broken');
        }
        $this->sent[] = [$subject, $text];
    }

    public function testTheSummaryGoesOutOncePerPeriodAndWaitsForTheReading(): void
    {
        $this->read(self::NOW, null);

        self::assertNull($this->run_(self::NOW, false));
        self::assertSame('sent', $this->run_(self::NOW, true));
        self::assertNull($this->run_(self::NOW + 3600, true));
        self::assertSame('sent', $this->run_(self::NOW + 86400, true));
        self::assertSame('ThreadCare: all 1 sites up to date', $this->sent[0][0]);
        self::assertStringContainsString('Site A: up to date', $this->sent[0][1]);
    }

    /** @return list<array{int}> how often the cron service calls, in seconds */
    public static function cronIntervals(): array
    {
        return [[600], [3600]];
    }

    #[DataProvider('cronIntervals')]
    public function testTheDailySummaryKeepsItsTimeOfDay(int $every): void
    {
        $this->read(self::NOW, null);
        mt_srand(1);
        $at = [];
        for ($i = 0; $i * $every < 30 * 86400; $i++) {
            // a cron service is a few seconds early or late
            $now = self::NOW + $i * $every + ($i === 0 ? 0 : mt_rand(-5, 5));
            if ($this->run_($now, true) === 'sent') {
                $at[] = $now;
            }
        }

        self::assertCount(30, $at);
        foreach ($at as $day => $now) {
            self::assertEqualsWithDelta(self::NOW + $day * 86400, $now, $every + 5, "mail $day");
        }
    }

    public function testAfterALongPauseTheSummaryComesOnceAndThenDaily(): void
    {
        $this->read(self::NOW, null);
        $this->run_(self::NOW, true);
        $back = self::NOW + 100 * 3600;

        self::assertSame('sent', $this->run_($back, true));
        self::assertNull($this->run_($back + 600, true));
        self::assertNull($this->run_($back + 86400 - 600, true));
        self::assertSame('sent', $this->run_($back + 86400, true));
    }

    public function testASiteThatStopsAnsweringIsMailedOnceAtTheSecondFailure(): void
    {
        $this->read(self::NOW, null);
        $this->run_(self::NOW, true);
        $this->sent = [];

        $this->read(self::NOW + 100, SiteState::Unreachable);
        self::assertNull($this->run_(self::NOW + 100, true), 'one failure may be a hiccup');

        $this->read(self::NOW + 3700, SiteState::Unreachable);
        $this->broken = true;
        self::assertSame('failed', $this->run_(self::NOW + 3700, true));
        $this->broken = false;
        self::assertSame('sent', $this->run_(self::NOW + 3800, true), 'a mail that failed is tried again');
        self::assertSame('ThreadCare: 1 site stopped answering', $this->sent[0][0]);

        $this->read(self::NOW + 7400, SiteState::Unreachable);
        self::assertNull($this->run_(self::NOW + 7400, true), 'told already');

        // it answers again, and stops again: a new alarm
        $this->read(self::NOW + 8000, null);
        $this->run_(self::NOW + 8000, true);
        $this->read(self::NOW + 9000, SiteState::Refused);
        $this->run_(self::NOW + 9000, true);
        $this->read(self::NOW + 13000, SiteState::Refused);
        self::assertSame('sent', $this->run_(self::NOW + 13000, true));
    }

    public function testSmtpSaysWhatItShould(): void
    {
        [$client, $server] = $this->server("220 hi\r\n250-x\r\n250 ok\r\n250 ok\r\n250 ok\r\n354 go\r\n250 queued\r\n");
        $settings = new MailSettings('to@example.org', 'from@example.org', 'smtp', 'mail.example', 25, 'none');

        (new SmtpMailer($settings, 5, static fn () => $client))->send('Hello', ".dot\nümlaut");

        $said = (string) stream_get_contents($server);
        self::assertStringContainsString("MAIL FROM:<from@example.org>\r\nRCPT TO:<to@example.org>\r\nDATA\r\n", $said);
        self::assertStringContainsString("\r\n\r\n..dot\r\n=C3=BCmlaut\r\n.\r\n", $said);
    }

    public function testARefusalNeverRepeatsThePassword(): void
    {
        // without a server that speaks TLS the login cannot be reached: the refusal comes at STARTTLS
        [$client, $open] = $this->server("220 hi\r\n250 ok\r\n454 not now\r\n");
        $settings = new MailSettings('to@example.org', 'from@example.org', 'smtp', 'mail.example', 587, 'starttls', 'me', 'top-secret');

        try {
            (new SmtpMailer($settings, 5, static fn () => $client))->send('Hello', 'x');
            self::fail('sent');
        } catch (MailFailed $e) {
            self::assertStringContainsString('454 not now', $e->getMessage());
            self::assertStringNotContainsString('top-secret', $e->getMessage());
            self::assertStringNotContainsString(base64_encode("\0me\0top-secret"), (string) stream_get_contents($open));
        }
    }

    public function testTheSummaryTellsWhatWasInstalledSinceTheLastOne(): void
    {
        $this->read(self::NOW, null);
        $runs = new RunStore($this->data);
        $old = new Run('r1', 'a', 'none', self::NOW - 200_000, [$this->done('plugin', 'old', '1.0', '1.1')]);
        $old->state = Run::DONE;
        $old->finished = self::NOW - 150_000;
        $byHand = new Run('r2', 'a', 'none', self::NOW - 5000, [$this->done('plugin', 'seo', '1.0', '1.1'), new Item('plugin', 'skipped', '1', '2')]);
        $byHand->state = Run::DONE;
        $byHand->finished = self::NOW - 4000;
        $byRules = new Run('r3', 'a', 'none', self::NOW - 3000, [$this->done('core', 'joomla', '5.4.9', '5.4.10')]);
        $byRules->byRules = true;
        $byRules->state = Run::FAILED;
        $byRules->finished = self::NOW - 100;
        foreach ([$old, $byHand, $byRules] as $run) {
            $runs->save($run);
        }
        $notifier = new Notifier($this->data, $this->store, fn (MailSettings $s, int $t): Mailer => $this, $runs);

        // the first summary looks back one period
        [$subject, $text] = $notifier->summary(self::NOW);
        self::assertStringContainsString('2 updates installed', $subject);
        self::assertStringContainsString('installed plugin seo 1.0 -> 1.1 (by hand', $text);
        self::assertStringContainsString('installed core joomla 5.4.9 -> 5.4.10 (automatically', $text);
        self::assertStringContainsString('an automatic run failed', $text);
        self::assertStringNotContainsString('plugin old', $text);
        self::assertStringNotContainsString('skipped', $text);

        // later ones only what came after the previous summary
        $notifier->run(self::NOW, true, 5);
        self::assertStringContainsString('2 updates installed', $this->sent[0][0]);
        [$subject, $text] = $notifier->summary(self::NOW + 90_000);
        self::assertStringNotContainsString('installed', $subject);
        self::assertStringNotContainsString('installed core', $text);
    }

    private function done(string $kind, string $id, string $from, string $to): Item
    {
        $item = new Item($kind, $id, $from, $to);
        $item->state = Item::DONE;

        return $item;
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badSettings(): iterable
    {
        yield 'a second header' => [['to' => "a@example.org\r\nBcc: b@example.org"]];
        yield 'two recipients' => [['to' => 'a@example.org, b@example.org']];
        yield 'a login without encryption' => [['security' => 'none', 'user' => 'me']];
        yield 'no host' => [['transport' => 'smtp']];
    }

    /** @param array<string, mixed> $values */
    #[DataProvider('badSettings')]
    public function testWhatIsRefused(array $values): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MailSettings(...$values + ['to' => 'to@example.org', 'from' => 'from@example.org']);
    }

    /** @return array{resource, resource} the end of the client, and what it sent */
    private function server(string $answers): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        fwrite($pair[1], $answers);

        return [$pair[0], $pair[1]];
    }

    public function testAVulnerabilityIsMailedAtOnceAndAgainOnceAnUpdateEndsIt(): void
    {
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
                return ['entries' => [new Entry('A', 'CVE-2026-1', [['vendor' => 'example.org', 'name' => 'Example Forms', 'versions' => '1.0-2.0']], 9.8, 1, 1, 'Title', 'https://example.org/A')], 'more' => false];
            }
        };
        $ledger = new Ledger($this->data, $this->store, [$source]);
        $notifier = new Notifier($this->data, $this->store, fn (MailSettings $s, int $t): Mailer => $this, null, $ledger);
        $read = function (int $at, ?string $offered) use ($ledger): void {
            $component = new Component('extension', 'component::com_exampleforms:1', 'Example Forms', '1.5', $offered, true);
            $this->store->saveReading('a', new Reading($at, null, '', $at, new Inventory('0.1.0', 'joomla', '6.0.0', '8.3.0', -1, 0, [$component], 1, [])));
            $ledger->update($at);
        };

        $read(self::NOW, null);
        $notifier->run(self::NOW, false, 5);
        self::assertSame([], $this->sent, 'the source has not been read through');

        (new Vulnerabilities($this->data, [$source]))->refresh(self::NOW, 5);
        $read(self::NOW + 1, null);
        self::assertSame('sent', $notifier->run(self::NOW + 1, false, 5));
        self::assertSame('ThreadCare: 1 known vulnerability to look at', $this->sent[0][0]);
        self::assertStringContainsString('Site A: Example Forms 1.5, CVE-2026-1, score 9.8', $this->sent[0][1]);
        self::assertStringContainsString('no update offered', $this->sent[0][1]);
        self::assertNull($notifier->run(self::NOW + 2, false, 5));
        self::assertStringContainsString('1 known vulnerability', $notifier->summary(self::NOW + 2)[1]);

        $read(self::NOW + 3, '2.1');
        self::assertSame('sent', $notifier->run(self::NOW + 3, false, 5));
        self::assertStringContainsString('update to 2.1 ends it', $this->sent[1][1]);
        self::assertNull($notifier->run(self::NOW + 4, false, 5));
    }

    private function read(int $at, ?SiteState $failure): void
    {
        $old = $this->store->reading('a');
        $this->store->saveReading('a', $failure === null
            ? new Reading($at, null, '', $at, new Inventory('0.1.0', 'joomla', '5.4.10', '8.3.0', -1, 0, [], 1, []))
            : new Reading($at, $failure, 'No answer.', $old->readAt, $old->inventory));
    }

    private function run_(int $now, bool $complete): ?string
    {
        return (new Notifier($this->data, $this->store, fn (MailSettings $s, int $t): Mailer => $this))->run($now, $complete, 5);
    }
}
