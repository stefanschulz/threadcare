<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\Base64Url;
use ThreadCare\Auth\CoseKey;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Tests\Support\SoftwareAuthenticator;
use ThreadCare\Tests\Support\TempDirectory;
use ThreadCare\Web\Request;
use ThreadCare\Web\Response;
use ThreadCare\Web\SecurityPage;
use ThreadCare\Web\Sessions;

final class SecurityPageTest extends TestCase
{
    use TempDirectory;

    private const string PASSWORD = 'a long enough password';
    private const string HOST = 'care.example.org';

    private string $data;
    private Sessions $sessions;
    private string $token;
    /** @var array<string, mixed> */
    private array $session = [];
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->data = $this->tempDirectory();
        (new AccountStore($this->data . '/account.json'))->setPassword(AccountStore::DEFAULT_USER, self::PASSWORD);
        $this->sessions = new Sessions($this->data . '/sessions');
        [$this->token] = $this->sessions->create();
    }

    protected function tearDown(): void
    {
        $this->cleanUpTempDirectories();
    }

    public function testAPasskeyIsAddedRenamedAndRemoved(): void
    {
        [$other] = $this->sessions->create();
        self::assertStringContainsString('Add a passkey', $this->call()->body);

        $page = $this->add('phone')->body;
        self::assertStringContainsString('The passkey is added.', $page);
        self::assertStringContainsString('not used yet', $page);
        self::assertNull($this->sessions->load($other), 'the other sessions end');
        self::assertNotNull($this->sessions->load($this->token));
        self::assertSame('https://' . self::HOST, $this->store()->origin());

        $id = Base64Url::encode($this->store()->all()[0]->credential->id);
        $this->call(['step' => 'rename', 'id' => $id, 'name' => 'old phone']);
        self::assertSame('old phone', $this->store()->all()[0]->name);

        self::assertSame(403, $this->call(['step' => 'remove', 'id' => $id, 'password' => 'not it'])->status);
        self::assertSame(1, $this->store()->count());

        self::assertStringContainsString('The passkey is removed.', $this->call(['step' => 'remove', 'id' => $id, 'password' => self::PASSWORD])->body);
        self::assertSame(0, $this->store()->count());
    }

    public function testWithoutThePasswordThereIsNoChallenge(): void
    {
        $answer = $this->call(['step' => 'options', 'password' => 'not it', 'name' => 'phone']);

        self::assertSame(403, $answer->status);
        self::assertStringNotContainsString('challenge', $answer->body);
        self::assertArrayNotHasKey('passkey', $this->session);
    }

    public function testAChallengeIsUsedOnce(): void
    {
        $options = $this->options('phone');
        $answer = self::device()->register($options);
        $this->finish($answer);

        self::assertSame(409, $this->finish($answer)->status);
        self::assertSame(1, $this->store()->count());
    }

    public function testAChallengeRunsOut(): void
    {
        $answer = self::device()->register($this->options('phone'));
        $this->now += 301;

        self::assertSame(409, $this->finish($answer)->status);
        self::assertSame(0, $this->store()->count());
    }

    public function testAnAnswerForAnotherAddressIsRefused(): void
    {
        $options = $this->options('phone');
        $device = new SoftwareAuthenticator(CoseKey::ES256, 'https://elsewhere.example.org', self::HOST);

        $page = $this->finish($device->register($options));

        self::assertSame(400, $page->status);
        self::assertSame(0, $this->store()->count());
    }

    public function testWithoutHttpsThePageSaysWhyNoneCanBeAdded(): void
    {
        $page = $this->call(https: false)->body;

        self::assertStringContainsString('Passkeys need a secure page', $page);
        self::assertStringNotContainsString('passkey-add', $page);
    }

    public function testADamagedFileIsSaid(): void
    {
        file_put_contents($this->data . '/passkeys.json', 'not json');

        $page = $this->call();

        self::assertSame(200, $page->status);
        self::assertStringContainsString('admin passkey remove-all', $page->body);
    }

    private function add(string $name): Response
    {
        return $this->finish(self::device()->register($this->options($name)));
    }

    /** @return array<string, mixed> */
    private function options(string $name): array
    {
        $answer = $this->call(['step' => 'options', 'password' => self::PASSWORD, 'name' => $name]);
        self::assertSame(200, $answer->status, $answer->body);
        $decoded = json_decode($answer->body, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['options']);

        return $decoded['options'];
    }

    /** @param array<string, mixed> $answer of the device */
    private function finish(array $answer): Response
    {
        self::assertIsArray($answer['transports']);

        return $this->call(['step' => 'register', 'transports' => implode(',', $answer['transports'])] + $answer);
    }

    /** @param array<string, mixed> $post */
    private function call(array $post = [], bool $https = true): Response
    {
        $request = new Request($post === [] ? 'GET' : 'POST', post: $post, headers: ['host' => self::HOST], https: $https);

        return (new SecurityPage($this->data, $this->sessions, $request, 'token', fn (): int => $this->now))->handle($this->session, $this->token);
    }

    private function store(): PasskeyStore
    {
        return new PasskeyStore($this->data . '/passkeys.json');
    }

    private static function device(): SoftwareAuthenticator
    {
        return new SoftwareAuthenticator(CoseKey::ES256, 'https://' . self::HOST, self::HOST);
    }
}
