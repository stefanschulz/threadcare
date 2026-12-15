<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Mail;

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
        self::assertStringContainsString('installed core joomla 5.4.9 -> 5.4.10 (by the rules', $text);
        self::assertStringContainsString('a run by the rules failed', $text);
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
