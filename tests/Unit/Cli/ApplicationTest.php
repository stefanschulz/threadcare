<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Cli;

use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\Entry;
use ThreadCare\Auth\CoseKey;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\Passkeys;
use ThreadCare\Tests\Support\SoftwareAuthenticator;
use ThreadCare\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;
use ThreadCare\Cli\Application;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

final class ApplicationTest extends TestCase implements Transport
{
    use TempDirectory;

    private string $directory;
    /** @var array{int, string}|null null for no answer */
    private ?array $answer;

    protected function setUp(): void
    {
        $this->directory = $this->tempDirectory();
        $inventory = new Inventory('0.1.0', 'joomla', '5.4.10', '8.3.0', -1, 0, [
            new Component('core', 'joomla', "Joomla\x1b[2J", '5.4.10', '5.4.12', true),
        ], 1, []);
        $this->answer = [200, $inventory->toJson()];
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function post(string $url, array $headers, string $body): array
    {
        return $this->answer ?? throw new ReadFailed(SiteState::Unreachable, 'No answer.');
    }

    public function testASiteIsAddedReadAndListed(): void
    {
        $pairing = Pairing::encode('https://example.org/index.php?threadcare=1', str_repeat('c', 64));

        [$code, $out] = $this->command(['site', 'add', 'My Site'], "$pairing\n");
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('my-site: read, 1 patch', $out);
        self::assertStringNotContainsString(str_repeat('c', 64), $out);

        self::assertStringContainsString('fresh', $this->command(['site', 'list'])[1]);
        self::assertStringNotContainsString("\x1b", $this->command(['site', 'show', 'my-site'])[1]);
        self::assertStringContainsString('my-site-2', $this->command(['site', 'add', 'My Site'], "$pairing\n")[1]);
    }

    public function testASiteIsNotRemovedWhileAnUpdateRuns(): void
    {
        $this->command(['site', 'add', 'a'], Pairing::encode('https://example.org/', str_repeat('c', 64)));
        $runs = new RunStore($this->directory);
        $run = new Run('r1', 'a', 'none', 1000, [new Item('core', 'joomla', '5.4.10', '5.4.12')]);
        $runs->save($run);

        [$code, $out] = $this->command(['site', 'remove', 'a'], '', $this->directory);

        self::assertSame(2, $code, $out);
        self::assertStringContainsString('An update of this site is running', $out);
        self::assertNotNull((new SiteStore($this->directory))->find('a'));

        $run->state = Run::DONE;
        $runs->save($run);
        self::assertSame(0, $this->command(['site', 'remove', 'a'], '', $this->directory)[0]);
        self::assertDirectoryDoesNotExist($this->directory . '/runs/a');
    }

    public function testASiteThatDoesNotAnswerKeepsItsOldListButIsNotUpToDate(): void
    {
        $this->command(['site', 'add', 'a'], Pairing::encode('https://example.org/', str_repeat('c', 64)));

        foreach ([[null, 'unreachable'], [[500, ''], 'unreachable'], [[404, ''], 'refused'], [[200, '<html>'], 'refused']] as [$answer, $state]) {
            $this->answer = $answer;
            [$code, $out] = $this->command(['check']);
            self::assertSame(1, $code);
            self::assertStringContainsString("a: $state", $out);
            self::assertStringContainsString('1 patch (old)', $this->command(['site', 'list'])[1]);
        }
    }

    public function testAnOldInventoryIsStale(): void
    {
        $store = new SiteStore($this->directory);
        $this->command(['site', 'add', 'a'], Pairing::encode('https://example.org/', str_repeat('c', 64)));
        $reading = $store->reading('a');

        self::assertSame(SiteState::Stale, $reading->state((int) $reading->readAt + Reading::STALE_AFTER + 1));
    }

    public function testWrongUse(): void
    {
        self::assertSame(2, $this->command(['site', 'add', 'a'], "nonsense\n")[0]);
        self::assertSame(2, $this->command(['check', 'none'])[0]);
        self::assertSame(2, $this->command(['site', 'remove', '../x'])[0]);
        self::assertSame(2, $this->command([])[0]);
    }

    public function testDoctorSaysWhatThisHostAllowsAndSucceedsWhenItCanRunThreadCare(): void
    {
        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        $code = (new Application(new SiteStore($this->directory), $this, STDIN, $out, null, $this->directory, sys_get_temp_dir()))->run(['doctor']);
        $out = (string) stream_get_contents($out, -1, 0);

        self::assertSame(0, $code, $out);
        self::assertStringContainsString('ok      PHP: ' . PHP_VERSION, $out);
        self::assertStringContainsString('Extension zlib: loaded', $out);
        self::assertStringContainsString('This host can run ThreadCare.', $out);
    }
    public function testPasskeysAreListedAndRemovedFromTheCommandLine(): void
    {
        $data = $this->directory . '/data';
        self::assertStringContainsString('No passkeys.', $this->command(['admin', 'passkey'], data: $data)[1]);

        $store = new PasskeyStore($data . '/passkeys.json');
        $handle = $store->userHandle();
        foreach (['phone', 'laptop', 'key'] as $name) {
            $rp = new Passkeys('care.example.org', 'https://care.example.org');
            $challenge = Passkeys::newChallenge();
            $device = new SoftwareAuthenticator(CoseKey::ES256, 'https://care.example.org', 'care.example.org');
            $made = $rp->verifyRegistration($challenge, $device->register($rp->registrationOptions($challenge, $handle, 'admin', [])), []);
            $store->add('admin', 'care.example.org', $handle, $made, $name, 'https://care.example.org');
        }

        [$code, $out] = $this->command(['admin', 'passkey', 'list'], data: $data);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Passkeys of care.example.org:', $out);
        self::assertStringContainsString('laptop', $out);

        self::assertStringContainsString('Removed the passkey "laptop".', $this->command(['admin', 'passkey', 'remove', 'laptop'], data: $data)[1]);
        self::assertSame(2, $this->command(['admin', 'passkey', 'remove', 'laptop'], data: $data)[0]);
        self::assertSame(2, $store->count());

        self::assertStringContainsString('Removed 2 passkey(s).', $this->command(['admin', 'passkey', 'remove-all'], data: $data)[1]);
        self::assertFileDoesNotExist($data . '/passkeys.json');
        self::assertStringContainsString('There were no passkeys.', $this->command(['admin', 'passkey', 'remove-all'], data: $data)[1]);

        $entries = (new ActivityLog($data . '/activity.log'))->recent();
        self::assertSame(['all', 'all', 'laptop'], array_map(static fn (Entry $e): mixed => $e->values['device'], $entries));
        self::assertSame('cli', $entries[0]->user);
    }

    public function testASiteTakenAwayFromTheCommandLineKeepsItsNameInTheActivity(): void
    {
        $data = $this->directory . '/data';
        (new SiteStore($this->directory))->save(new Site('a', 'The site', 'https://a.example/index.php?threadcare=1', str_repeat('c', 64)));

        self::assertSame(0, $this->command(['site', 'set', 'a', 'backup', '-'], data: $data)[0]);
        self::assertSame(0, $this->command(['site', 'remove', 'a'], data: $data)[0]);
        self::assertSame(2, $this->command(['site', 'remove', 'a'], data: $data)[0]);

        $entries = (new ActivityLog($data . '/activity.log'))->recent();
        self::assertSame(['site.remove', 'site.update-choice'], array_map(static fn (Entry $e): string => $e->event, $entries));
        self::assertSame(['a', 'The site', 'cli'], [$entries[0]->site, $entries[0]->name, $entries[0]->user]);
        self::assertSame('nothing', $entries[1]->values['choice']);
    }

    public function testADamagedPasskeyFileIsSaidAndCanBeRemoved(): void
    {
        $data = $this->directory . '/data';
        mkdir($data, 0700, true);
        file_put_contents($data . '/passkeys.json', 'not json');

        [$code, $out] = $this->command(['admin', 'passkey'], data: $data);
        self::assertSame(2, $code, $out);
        self::assertStringContainsString('The password login is not affected.', $out);

        self::assertStringContainsString('could not be read and is removed', $this->command(['admin', 'passkey', 'remove-all'], data: $data)[1]);
    }

    /**
     * @param list<string> $args
     * @return array{int, string}
     */
    private function command(array $args, string $input = '', ?string $data = null): array
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($in);
        self::assertNotFalse($out);
        fwrite($in, $input);
        rewind($in);
        $code = (new Application(new SiteStore($this->directory), $this, $in, $out, null, $data))->run($args);

        return [$code, (string) stream_get_contents($out, -1, 0)];
    }
}
