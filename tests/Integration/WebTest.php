<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ThreadCare\Auth\Totp;

/**
 * The web interface as a browser sees it, on web-small (5 s, 64 MB), against the paired Joomla 6 site. It empties the data of
 * that instance. Start it with: docker compose --profile tools up -d web-small
 */
final class WebTest extends TestCase
{
    private const URL = 'http://web-small/';
    private const PASSWORD = 'Stack-test-password-1';
    /** The data of web-small in the tools container. A fixed path, because the test empties it. */
    private const DATA = '/cron-data';

    /** @var array<string, string> */
    private array $cookies = [];
    /** @var list<string> the header lines of the last answer */
    private array $headers = [];

    protected function setUp(): void
    {
        if (!is_dir(self::DATA) || @file_get_contents(self::URL . 'app.css') === false) {
            self::markTestSkipped('web-small is not running');
        }
        $this->empty(self::DATA);
    }

    public function testFromAnEmptyDataDirectoryToTheOverview(): void
    {
        $pairingFile = dirname(__DIR__, 2) . '/.cache/stack/joomla6.pairing';
        if (!is_file($pairingFile)) {
            self::markTestSkipped('joomla6 is not paired (tests/stack/pair-joomla.sh)');
        }

        [$status, $page] = $this->get('');
        self::assertSame(200, $status);
        self::assertStringContainsString('Set up ThreadCare', $page);
        preg_match('/[0-9a-f]{64}/', (string) file_get_contents(self::DATA . '/setup-key.php'), $key);
        self::assertSame(303, $this->post('', ['key' => $key[0] ?? '', 'password' => self::PASSWORD, 'repeat' => self::PASSWORD])[0]);
        self::assertSame(303, $this->post('?page=login', ['password' => self::PASSWORD])[0]);

        $page = $this->get('')[1];
        self::assertStringContainsString('<svg class="qr"', $page);
        preg_match('#Key: <code>([A-Z2-7 ]+)</code>#', $page, $secret);
        $code = Totp::code(str_replace(' ', '', $secret[1] ?? ''), Totp::step(time()));
        [$status, $page] = $this->post('', ['csrf' => $this->csrf($page), 'code' => $code]);
        self::assertSame(200, $status, $page);
        preg_match('/[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}/', $page, $recovery);

        $csrf = $this->csrf($this->get('?page=add')[1]);
        self::assertSame(303, $this->post('?page=add', ['csrf' => $csrf, 'name' => 'Joomla six', 'pairing' => (string) file_get_contents($pairingFile)])[0]);
        $overview = $this->get('')[1];
        self::assertStringContainsString('class="state Fresh"', $overview);
        self::assertStringContainsString('joomla 6.', $overview);
        self::assertStringContainsString('/cron/', $overview);
        self::assertStringContainsString('Pending updates', $this->get('?page=site&id=joomla-six')[1]);
        self::assertSame(303, $this->post('?page=check&id=joomla-six', ['csrf' => $csrf])[0]);

        // logged out, everything is closed again; a recovery code stands in for the app
        $this->post('?page=logout', ['csrf' => $csrf]);
        self::assertSame(303, $this->get('?page=site&id=joomla-six')[0]);
        $this->post('?page=login', ['password' => self::PASSWORD]);
        $page = $this->get('')[1];
        self::assertStringContainsString('Second factor', $page);
        self::assertSame(303, $this->post('', ['csrf' => $this->csrf($page), 'code' => $recovery[0] ?? ''])[0]);
        self::assertStringContainsString('Joomla six', $this->get('')[1]);
    }

    public function testTheDataCannotBeFetched(): void
    {
        $this->get('');

        foreach (['data/account.json', '../data/account.json', 'setup-key.php'] as $path) {
            [, $body] = $this->get($path);
            self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}|argon2/', $body, $path);
        }
    }

    private function csrf(string $page): string
    {
        preg_match('/name="csrf" value="([0-9a-f]+)"/', $page, $match);

        return $match[1] ?? '';
    }

    /** @return array{int, string} */
    private function get(string $path): array
    {
        return $this->send('GET', $path, '');
    }

    /**
     * @param array<string, string> $form
     * @return array{int, string}
     */
    private function post(string $path, array $form): array
    {
        return $this->send('POST', $path, http_build_query($form));
    }

    /** @return array{int, string} */
    private function send(string $method, string $path, string $body): array
    {
        $cookies = [];
        foreach ($this->cookies as $name => $value) {
            $cookies[] = "$name=$value";
        }
        $answer = file_get_contents(self::URL . $path, false, stream_context_create(['http' => [
            'method' => $method,
            'header' => "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://web-small\r\nCookie: " . implode('; ', $cookies) . "\r\n",
            'content' => $body,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 30,
        ]]));
        $this->headers = $http_response_header;
        foreach ($this->headers as $line) {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $match) === 1) {
                $this->cookies[$match[1]] = $match[2];
            }
        }
        preg_match('#^HTTP/\S+ (\d+)#', $this->headers[0] ?? '', $match);

        return [(int) ($match[1] ?? 0), (string) $answer];
    }

    private function empty(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = "$directory/$entry";
            if (is_dir($path)) {
                $this->empty($path);
                rmdir($path);
            } else {
                unlink($path);
            }
        }
    }
}
