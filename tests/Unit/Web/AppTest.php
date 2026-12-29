<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Activity\Entry;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\CoseKey;
use ThreadCare\Auth\Passkeys;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\Totp;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Protocol\Presence;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Site\SiteState;
use ThreadCare\Updating\RunStore;
use ThreadCare\Tests\Support\SoftwareAuthenticator;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Web\App;
use ThreadCare\Web\Request;
use ThreadCare\Web\Response;
use ThreadCare\Web\Sessions;

/** Who gets to see and change what. */
final class AppTest extends TestCase implements Transport
{
    use TempDirectory;

    private const PASSWORD = 'correct horse battery';

    private string $data;
    private string $cookie = '';
    /** What happens while the site is being asked, the request that asks it still running. */
    private ?Closure $during = null;
    /** How many the site says are at work; null for a connector that cannot say. */
    private ?int $presence = 0;

    protected function setUp(): void
    {
        $this->data = $this->tempDirectory() . '/data';
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function post(string $url, array $headers, string $body): array
    {
        [$during, $this->during] = [$this->during, null];
        if ($during !== null) {
            $during();
        }

        if (str_contains($body, '"presence"')) {
            return $this->presence === null ? [404, ''] : [200, (new Presence($this->presence, time(), 900))->toJson()];
        }

        return [200, (new Inventory('0.1.0', 'joomla', '5.4.10', '8.3.0', -1, 0, [
            new Component('extension', 'x', '<script>alert(1)</script>', '1.0.0', '1.0.1', true),
        ], 1, []))->toJson()];
    }

    public function testTheFirstVisitNeedsTheKeyFromTheFile(): void
    {
        self::assertStringContainsString('setup-key.php', $this->call('GET', '')->body);
        $form = ['password' => self::PASSWORD, 'repeat' => self::PASSWORD];

        self::assertSame(403, $this->call('POST', '', ['key' => str_repeat('0', 64)] + $form)->status);
        self::assertFalse((new AccountStore($this->data . '/account.json'))->exists());

        preg_match('/[0-9a-f]{64}/', (string) file_get_contents($this->data . '/setup-key.php'), $key);
        self::assertSame(303, $this->call('POST', '', ['key' => $key[0] ?? ''] + $form)->status);
        self::assertFileDoesNotExist($this->data . '/setup-key.php');
        self::assertStringContainsString('name="password"', $this->call('GET', '')->body);
    }

    public function testSettingUpAnewRemovesThePasskeysThatAreThere(): void
    {
        is_dir($this->data) || mkdir($this->data, 0700, true);
        file_put_contents($this->data . '/passkeys.json', 'left over');
        $this->call('GET', '');
        preg_match('/[0-9a-f]{64}/', (string) file_get_contents($this->data . '/setup-key.php'), $key);

        $this->call('POST', '', ['key' => $key[0] ?? '', 'password' => 'a long enough password', 'repeat' => 'a long enough password']);

        self::assertFileExists($this->data . '/account.json');
        self::assertFileDoesNotExist($this->data . '/passkeys.json');
    }

    public function testAPasskeyLogsInWithBothFactorsAndItsChallengeOnce(): void
    {
        (new AccountStore($this->data . '/account.json'))->setPassword(AccountStore::DEFAULT_USER, self::PASSWORD);
        self::assertStringNotContainsString('passkey-login', $this->call('GET', '')->body, 'no button without a passkey');
        $device = $this->passkey();
        self::assertStringContainsString('passkey-login', $this->call('GET', '')->body);

        [$answer, $challenge] = $this->ask($device);
        $login = $this->call('POST', 'passkey', ['step' => 'login'] + $answer, cookies: ['tc_passkey' => $challenge]);
        self::assertSame(303, $login->status, $login->body);
        self::assertStringContainsString('Add a site', $this->call('GET', '')->body, 'no code is asked for');
        $login = (new ActivityLog($this->data . '/activity.log'))->recent()[0];
        self::assertSame(['login', 'a passkey'], [$login->event, $login->values['via']]);
        self::assertNotNull((new PasskeyStore($this->data . '/passkeys.json'))->all()[0]->lastUsed);

        $this->cookie = '';
        $again = $this->call('POST', 'passkey', ['step' => 'login'] + $answer, cookies: ['tc_passkey' => $challenge]);
        self::assertSame(403, $again->status);
        self::assertSame('', $this->cookie);
    }

    public function testAPasskeyLoginNeedsItsChallengeAndARightAnswer(): void
    {
        (new AccountStore($this->data . '/account.json'))->setPassword(AccountStore::DEFAULT_USER, self::PASSWORD);
        $device = $this->passkey();
        [$answer, $challenge] = $this->ask($device);

        self::assertSame(403, $this->call('POST', 'passkey', ['step' => 'login'] + $answer)->status, 'without the cookie');
        self::assertSame(403, $this->call('POST', 'passkey', ['step' => 'login'] + $answer, cookies: ['tc_passkey' => $challenge . '0'])->status);
        [$unchecked, $other] = $this->ask($device, ['flags' => 1]);
        self::assertSame(403, $this->call('POST', 'passkey', ['step' => 'login'] + $unchecked, cookies: ['tc_passkey' => $other])->status, 'the person was not checked');
        self::assertSame('', $this->cookie);
        self::assertStringContainsString('passkey refused', (string) file_get_contents($this->data . '/auth.log'));
    }

    private function passkey(): SoftwareAuthenticator
    {
        $rp = new Passkeys('care.example', 'https://care.example');
        $store = new PasskeyStore($this->data . '/passkeys.json');
        $handle = $store->userHandle();
        $challenge = Passkeys::newChallenge();
        $device = new SoftwareAuthenticator(CoseKey::ES256, 'https://care.example', 'care.example');
        $made = $rp->verifyRegistration($challenge, $device->register($rp->registrationOptions($challenge, $handle, 'admin', [])), []);
        $store->add('admin', 'care.example', $handle, $made, 'phone', 'https://care.example');

        return $device;
    }

    /**
     * @param array<string, mixed> $spoil
     *
     * @return array{array<string, mixed>, string} the answer of the device, and the cookie of the challenge
     */
    private function ask(SoftwareAuthenticator $device, array $spoil = []): array
    {
        $response = $this->call('POST', 'passkey', ['step' => 'options']);
        $cookie = '';
        foreach ($response->headers as $line) {
            if (preg_match('/^Set-Cookie: tc_passkey=([^;]*);.*HttpOnly/', $line, $match) === 1) {
                $cookie = $match[1];
            }
        }
        $decoded = json_decode($response->body, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['options']);

        return [$device->login($decoded['options'], $spoil), $cookie];
    }

    public function testNothingIsOpenWithoutPasswordAndSecondFactor(): void
    {
        (new AccountStore($this->data . '/account.json'))->setPassword(AccountStore::DEFAULT_USER, self::PASSWORD);

        foreach (['add', 'site', 'check', 'readall', 'edit', 'remove', 'system'] as $page) {
            self::assertContains('Location: ?page=login', $this->call('GET', $page)->headers, $page);
        }
        self::assertSame(403, $this->call('POST', 'login', ['password' => 'wrong password'])->status);
        self::assertSame('', $this->cookie);
        self::assertSame(303, $this->call('POST', 'login', ['password' => self::PASSWORD])->status);
        self::assertNotSame('', $this->cookie);

        // the password alone leads to the second factor, wherever one tries to go
        $page = $this->call('GET', 'add')->body;
        self::assertStringContainsString('Set up the second factor', $page);
        self::assertStringNotContainsString('name="pairing"', $page);
        self::assertStringNotContainsString('Add a site', $page);
        $this->call('POST', 'add', ['csrf' => $this->csrf($page), 'name' => 'x', 'pairing' => $this->pairing()]);
        self::assertDirectoryDoesNotExist($this->data . '/sites');
    }

    public function testALoggedInAdministratorAddsAndReadsASite(): void
    {
        $secret = $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $form = ['name' => 'My <site>', 'pairing' => $this->pairing()];

        self::assertSame(403, $this->call('POST', 'add', $form)->status, 'no token');
        self::assertSame(403, $this->call('POST', 'add', ['csrf' => $csrf] + $form, ['origin' => 'https://evil.example'])->status);
        self::assertDirectoryDoesNotExist($this->data . '/sites');

        self::assertSame(303, $this->call('POST', 'add', ['csrf' => $csrf] + $form)->status);
        $site = $this->call('GET', 'site', query: ['id' => 'my-site'])->body;
        self::assertStringContainsString('My &lt;site&gt;', $site);
        self::assertStringContainsString('1.0.1', $site);
        self::assertStringNotContainsString('<script>', $site);
        self::assertStringNotContainsString(str_repeat('c', 64), $site);
        $overview = $this->call('GET', '')->body;
        self::assertStringContainsString('<span class="ver">1.0.0 → 1.0.1</span><span class="badge k-patch">patch</span>', $overview);
        self::assertStringContainsString('1 active', $overview);
        self::assertStringContainsString('1 update</span>', $overview);
        self::assertStringContainsString('Connector 0.1.0 is installed, ', $overview);
        self::assertStringNotContainsString('<script>', $overview);
        $cron = $this->call('GET', 'system', query: ['part' => 'cron'])->body;
        self::assertStringContainsString('/cron/', $cron);
        self::assertStringContainsString('data-copy="#cron-address"', $cron);

        $id = ['id' => 'my-site'];
        self::assertSame(400, $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'name', 'name' => ''], query: $id)->status);
        self::assertSame(400, $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'pairing', 'pairing' => 'nonsense'], query: $id)->status);
        self::assertSame(303, $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'name', 'name' => 'Renamed'], query: $id)->status);
        $page = $this->call('GET', 'site', query: $id)->body;
        self::assertStringContainsString('Renamed', $page);
        self::assertStringContainsString('1.0.1', $page, 'what was read is kept');
        self::assertSame(303, $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'pairing', 'pairing' => $this->pairing()], query: $id)->status);
        self::assertStringContainsString('Paired again', $this->call('GET', 'site', query: $id)->body);

        $read = $this->call('POST', 'readall', ['csrf' => $csrf]);
        self::assertStringContainsString('Location: ./', implode("\n", $read->headers));
        self::assertMatchesRegularExpression('/Read \d+ sites?\./', $this->call('GET', '')->body);

        $this->call('POST', 'remove', ['csrf' => $csrf], query: ['id' => 'my-site']);
        self::assertFileExists($this->data . '/sites/my-site.json', 'not without the tick');
        $this->call('POST', 'remove', ['csrf' => $csrf, 'sure' => '1'], query: ['id' => 'my-site']);
        self::assertFileDoesNotExist($this->data . '/sites/my-site.json');

        // the next login asks for the factor, and the code of the enrolment is spent
        $this->call('POST', 'logout', ['csrf' => $csrf]);
        $this->call('POST', 'login', ['password' => self::PASSWORD]);
        $page = $this->call('GET', '')->body;
        self::assertStringContainsString('Second factor', $page);
        self::assertSame(403, $this->call('POST', '', ['csrf' => $this->csrf($page), 'code' => Totp::code($secret, Totp::step(time()))])->status);
        self::assertSame(303, $this->call('POST', '', ['csrf' => $this->csrf($page), 'code' => Totp::code($secret, Totp::step(time()) + 1)])->status);
        self::assertStringContainsString('Add a site', $this->call('GET', '')->body);
    }

    public function testWhatTheAdministratorDoesLeavesItsTraceInTheActivity(): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'My site', 'pairing' => $this->pairing()]);
        $id = ['id' => 'my-site'];
        $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'name', 'name' => 'Renamed'], query: $id);
        $this->call('POST', 'edit', ['csrf' => $csrf, 'part' => 'pairing', 'pairing' => $this->pairing()], query: $id);
        $this->call('POST', 'check', ['csrf' => $csrf], query: $id);
        $this->call('POST', 'readall', ['csrf' => $csrf]);
        $this->call('POST', 'system', ['csrf' => $csrf, 'to' => 'to@example.org', 'from' => 'from@example.org', 'summary' => 'daily', 'transport' => 'smtp', 'host' => 'mail.example', 'port' => '587', 'security' => 'starttls', 'user' => 'me', 'password' => 'smtp-secret']);
        $overview = $this->call('GET', '')->body;
        self::assertStringContainsString('<h2>Recent activity</h2>', $overview);
        self::assertStringContainsString('All sites read by hand', $overview);
        self::assertStringContainsString('part=activity">See more', $overview);

        $page = $this->call('GET', 'system', query: ['part' => 'activity'])->body;
        self::assertStringContainsString('aria-current="page">Activity', $page);
        self::assertStringContainsString('Site renamed from My site', $page);
        self::assertStringContainsString('Mail settings changed', $page);
        self::assertStringNotContainsString('Site removed', $page);
        self::assertLessThan(strpos($page, 'Site added'), strpos($page, 'Mail settings changed'), 'the newest first');
        self::assertStringContainsString('href="?page=site&amp;id=my-site">Renamed</a>', $page);
        self::assertStringContainsString('you</td>', $page);

        $login = $this->call('GET', 'system', query: ['part' => 'activity', 'kind' => 'login'])->body;
        self::assertStringContainsString('Second factor set up', $login);
        self::assertStringNotContainsString('Site added', $login);
        $one = $this->call('GET', 'system', query: ['part' => 'activity', 'site' => 'nothing', 'kind' => '<b>'])->body;
        self::assertStringContainsString('Nothing of this kind has happened yet.', $one);
        self::assertStringNotContainsString('<b>', $one);

        $this->call('POST', 'remove', ['csrf' => $csrf, 'sure' => '1'], query: $id);
        self::assertStringContainsString('Renamed <small>(removed)</small>', $this->call('GET', 'system', query: ['part' => 'activity'])->body);
        $this->call('POST', 'logout', ['csrf' => $csrf]);
        $this->call('POST', 'login', ['password' => 'not the password at all']);

        $log = new ActivityLog($this->data . '/activity.log');
        $entries = array_reverse($log->recent(50));
        self::assertSame(
            ['two-factor.on', 'login', 'site.add', 'site.rename', 'site.pair', 'read.manual', 'read.all', 'mail.settings', 'site.remove', 'logout', 'login.failed'],
            array_map(static fn (Entry $e): string => $e->event, $entries),
        );
        self::assertSame('password and code', $entries[1]->values['via']);
        self::assertSame(['my-site', 'Renamed'], [$entries[4]->site, $entries[4]->name], 'the name at the time');
        self::assertSame('My site', $entries[3]->values['from']);
        self::assertSame('wrong password', $entries[10]->values['reason']);
        self::assertSame('-', $entries[10]->user);
        $raw = (string) file_get_contents($this->data . '/activity.log');
        self::assertStringNotContainsString('smtp-secret', $raw);
        self::assertStringNotContainsString(self::PASSWORD, $raw);
        self::assertStringNotContainsString('not the password', $raw);
        self::assertStringNotContainsString(str_repeat('c', 64), $raw);
    }

    public function testTheMailPasswordIsNeitherShownNorTakenToAnotherServer(): void
    {
        $this->logIn();
        $form = ['csrf' => $this->csrf($this->call('GET', 'system')->body), 'to' => 'to@example.org', 'from' => 'from@example.org',
            'summary' => 'daily', 'transport' => 'smtp', 'host' => 'mail.example', 'port' => '587', 'security' => 'starttls',
            'user' => 'me', 'password' => 'smtp-secret'];
        self::assertStringNotContainsString('smtp-secret', $this->call('POST', 'system', $form)->body);

        $this->call('POST', 'system', ['password' => ''] + $form);
        self::assertSame('smtp-secret', MailSettings::load($this->data)?->password);
        $this->call('POST', 'system', ['password' => '', 'host' => 'other.example'] + $form);
        self::assertSame('', MailSettings::load($this->data)->password);
    }

    public function testTheSourcesOfVulnerabilitiesAreChosen(): void
    {
        $this->logIn();
        $page = $this->call('GET', 'system', query: ['part' => 'vulnerabilities'])->body;
        self::assertStringContainsString('name="euvd" value="1" checked', $page);
        self::assertStringNotContainsString('name="nvd" value="1" checked', $page);
        self::assertStringNotContainsString('certified by the NVD', $page);

        $saved = $this->call('POST', 'system', ['csrf' => $this->csrf($page), 'nvd' => '1'], query: ['part' => 'vulnerabilities'])->body;

        self::assertStringContainsString('name="nvd" value="1" checked', $saved);
        self::assertStringNotContainsString('name="euvd" value="1" checked', $saved);
        self::assertStringContainsString('not endorsed or certified by the NVD', $this->call('GET', 'vulnerabilities')->body);
    }

    /** @return string the secret of the second factor */
    /** @return array<string, array{string}> */
    public static function endsOfASession(): array
    {
        return ['logged out in another tab' => ['logout'], 'ended by a new password' => ['password']];
    }

    /** A request that takes long must not bring back a session that ended while it ran. */
    #[DataProvider('endsOfASession')]
    public function testASessionThatEndedWhileARequestRanStaysEnded(string $how): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'x', 'pairing' => $this->pairing()]);
        $cookie = $this->cookie;
        $this->during = function () use ($how, $csrf, $cookie): void {
            if ($how === 'logout') {
                $this->call('POST', 'logout', ['csrf' => $csrf]);
                $this->cookie = $cookie;
            } else {
                (new Sessions($this->data . '/sessions'))->destroyExcept('');
            }
            self::assertSame(303, $this->call('GET', 'add')->status, 'ended while the other request runs');
        };

        $this->call('POST', 'check', ['csrf' => $csrf], query: ['id' => 'x']);

        self::assertNull($this->during, 'the site was asked');
        self::assertSame(303, $this->call('GET', 'add')->status, 'and it stays ended');
    }

    public function testASiteIsNotRemovedWhileAnUpdateRunsAndItsHistoryGoesWithIt(): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'x', 'pairing' => $this->pairing()]);
        $runs = new RunStore($this->data);
        $run = new Run('r1', 'x', 'none', 1000, [new Item('extension', 'x', '1.0.0', '1.0.1')]);
        $runs->save($run);
        (new ActivityLog($this->data . '/activity.log'))->record('run.start', 'admin', '', ['site' => 'x', 'name' => 'x', 'run' => 'r1']);
        self::assertStringContainsString('run=r1">Details', $this->call('GET', '')->body);

        $refused = $this->call('POST', 'remove', ['csrf' => $csrf, 'sure' => '1'], query: ['id' => 'x']);

        self::assertSame(409, $refused->status);
        self::assertStringContainsString('href="?page=run&amp;id=x&amp;run=r1"', $refused->body);
        self::assertNotNull((new SiteStore($this->data))->find('x'));

        $run->state = Run::DONE;
        $runs->save($run);
        self::assertSame(303, $this->call('POST', 'remove', ['csrf' => $csrf, 'sure' => '1'], query: ['id' => 'x'])->status);
        self::assertDirectoryDoesNotExist($this->data . '/runs/x');
        // the activity keeps what was done, without a way to what is gone
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'x', 'pairing' => $this->pairing()]);
        $overview = $this->call('GET', '')->body;
        self::assertStringContainsString('Update run started', $overview);
        self::assertStringNotContainsString('run=r1', $overview);
    }

    /** Success fades on the page; what went wrong has to stay, and to look like it. */
    public function testWhatWentWrongIsNotShownAsSuccess(): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'x', 'pairing' => $this->pairing()]);
        $id = ['id' => 'x'];
        $said = function (string $page, array $query, array $post) use ($csrf): string {
            $answer = $this->call('POST', $post[0], ['csrf' => $csrf] + $post[1], query: $query);
            self::assertSame(303, $answer->status);
            preg_match('#<p class="notice (\w+)" role="alert">([^<]*)</p>#', $this->call('GET', $page, query: $query)->body, $notice);

            return ($notice[1] ?? '') . ': ' . ($notice[2] ?? '');
        };

        self::assertSame('ok: The site was read.', $said('site', $id, ['check', []]));
        $this->during = static function (): void {
            throw new ReadFailed(SiteState::Unreachable, 'gone');
        };
        self::assertSame('error: The site could not be read.', $said('site', $id, ['check', []]));
        self::assertStringStartsWith('error: Nothing was started. A site: ', $said('pending', [], ['startall', ['u0' => 'gone|extension x 1.0.1']]));
        self::assertStringStartsWith('error: Not saved: ', $said('site', $id, ['edit', ['part' => 'window', 'own' => '1']]));
        self::assertStringStartsWith('error: Not saved: ', $said('site', $id, ['edit', ['part' => 'rules', 'wait' => 'soon']]));
        self::assertStringStartsWith('error: Not saved: ', $said('schedule', [], ['schedule', ['do' => 'window']]));
        self::assertSame('warning: Tick the sites first.', $said('schedule', [], ['schedule', ['do' => 'on']]));
        self::assertStringStartsWith('ok: Saved', $said('site', $id, ['edit', ['part' => 'name', 'name' => 'x']]));
        self::assertSame('warning: Tick the box to remove the site.', $said('site', $id, ['remove', []]));
    }

    private function logIn(): string
    {
        (new AccountStore($this->data . '/account.json'))->setPassword(AccountStore::DEFAULT_USER, self::PASSWORD);
        $this->call('POST', 'login', ['password' => self::PASSWORD]);
        $page = $this->call('GET', '')->body;
        preg_match('#Key: <code>([A-Z2-7 ]+)</code>#', $page, $match);
        $secret = str_replace(' ', '', $match[1] ?? '');
        $done = $this->call('POST', '', ['csrf' => $this->csrf($page), 'code' => Totp::code($secret, Totp::step(time()))]);
        self::assertStringContainsString('Recovery codes', $done->body);

        return $secret;
    }

    private function pairing(): string
    {
        return Pairing::encode('https://example.org/index.php?threadcare=1', str_repeat('c', 64));
    }

    private function csrf(string $page): string
    {
        preg_match('/name="csrf" value="([0-9a-f]+)"/', $page, $match);

        return $match[1] ?? '';
    }

    public function testWhoIsAtWorkIsAskedOnDemandAndNeverGuessed(): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);
        $this->call('POST', 'add', ['csrf' => $csrf, 'name' => 'x', 'pairing' => $this->pairing()]);

        $page = $this->call('GET', 'presence')->body;
        self::assertStringContainsString('Check now', $page);
        self::assertStringNotContainsString('free', $page);
        self::assertStringContainsString('All sites are free.', $this->call('POST', 'presence', ['csrf' => $csrf])->body);

        // the site of this test is a Joomla site
        $ticked = $this->call('POST', 'presence', ['csrf' => $csrf, 's_x' => '1', 'show' => 'joomla'])->body;
        self::assertStringContainsString('All sites are free.', $ticked);
        self::assertStringContainsString('name="s_x" value="1" aria-label="Select x" checked', $ticked);
        self::assertStringContainsString('There was no site to ask.', $this->call('POST', 'presence', ['csrf' => $csrf, 'show' => 'wordpress'])->body);
        $this->presence = 2;
        self::assertStringContainsString('Somebody is at work on 1 site.', $this->call('POST', 'presence', ['csrf' => $csrf])->body);
        self::assertSame(303, $this->call('POST', 'presence', ['csrf' => $csrf], query: ['id' => 'x'])->status);
        self::assertStringContainsString('2 people are at work', $this->call('GET', 'site', query: ['id' => 'x'])->body);
        $confirm = $this->call('POST', 'confirm', ['csrf' => $csrf, 'c0' => 'extension x'], query: ['id' => 'x'])->body;
        self::assertStringContainsString('2 people are at work', $confirm);
        self::assertStringContainsString('Update now', $confirm);

        $this->presence = null;
        $page = $this->call('POST', 'presence', ['csrf' => $csrf])->body;
        self::assertStringContainsString('1 site cannot say.', $page);
        self::assertStringNotContainsString('All sites are free.', $page);

        self::assertSame(403, $this->call('POST', 'presence')->status);
    }

    public function testTheChosenSchemeIsKeptInACookie(): void
    {
        $this->logIn();
        $csrf = $this->csrf($this->call('GET', 'add')->body);

        $chosen = $this->call('POST', 'theme', ['csrf' => $csrf, 'theme' => 'dark'], ['referer' => 'https://care.example/index.php?page=system&part=cron']);
        self::assertContains('Location: ?page=system&part=cron', $chosen->headers);
        self::assertStringContainsString('Set-Cookie: tc_theme=dark; Path=/; Max-Age=31536000; ', implode("\n", $chosen->headers));
        $forged = $this->call('POST', 'theme', ['csrf' => $csrf, 'theme' => "x\r\nevil"], ['referer' => 'https://care.example/?page=<x>']);
        self::assertContains('Location: ./', $forged->headers);
        self::assertStringContainsString('Set-Cookie: tc_theme=; Path=/; Max-Age=0; ', implode("\n", $forged->headers));

        $folded = $this->call('POST', 'menu', ['csrf' => $csrf, 'menu' => 'collapsed']);
        self::assertStringContainsString('Set-Cookie: tc_nav=collapsed; Path=/; Max-Age=31536000; SameSite', implode("\n", $folded->headers));
        self::assertStringContainsString('<html lang="en" data-nav="collapsed">', $this->call('GET', '', nav: 'collapsed')->body);

        // the login pages obey it too
        $this->cookie = '';
        self::assertStringContainsString('<html lang="en" data-theme="dark">', $this->call('GET', '', theme: 'dark')->body);
        self::assertStringContainsString('<html lang="en">', $this->call('GET', '', theme: 'blue')->body);
    }

    /**
     * @param array<string, mixed>  $post
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     */
    private function call(string $method, string $page, array $post = [], array $headers = [], array $query = [], ?string $theme = null, ?string $nav = null, array $cookies = []): Response
    {
        $request = new Request(
            $method,
            ($page === '' ? [] : ['page' => $page]) + $query,
            $post,
            ($this->cookie === '' ? [] : ['tc_session' => $this->cookie]) + ($theme === null ? [] : ['tc_theme' => $theme]) + ($nav === null ? [] : ['tc_nav' => $nav]) + $cookies,
            $headers + ['host' => 'care.example'],
            true,
            '192.0.2.1',
        );
        $response = (new App($this->data, fn (int $timeout): Transport => $this))->handle($request);
        foreach ($response->headers as $line) {
            if (preg_match('/^Set-Cookie: tc_session=([0-9a-f]*);/', $line, $match) === 1) {
                $this->cookie = $match[1];
            }
        }

        return $response;
    }
}
