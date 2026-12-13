<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\TestCase;
use ThreadCare\Auth\Totp;
use ThreadCare\Protocol\Pairing;

/**
 * The proof of stage 1 (docs/PHASE1.md), as a browser and a cron service see it: from an empty data directory on web-small
 * (5 s, 64 MB) with all paired test sites and one that does not exist. It empties the data of that instance. Start it with:
 * docker compose --profile tools up -d web-small
 */
final class WebTest extends TestCase
{
    private const URL = 'http://web-small/';
    private const PASSWORD = 'Stack-test-password-1';
    /** The data of web-small in the tools container. A fixed path, because the test empties it. */
    private const DATA = '/cron-data';
    private const SITES = ['joomla5', 'joomla6', 'joomlafloor', 'wordpress7', 'wordpress6', 'wordpressfloor'];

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

    public function testStageOneFromAnEmptyDataDirectory(): void
    {
        $pairings = [];
        foreach (self::SITES as $site) {
            $file = dirname(__DIR__, 2) . "/.cache/stack/$site.pairing";
            if (!is_file($file)) {
                self::markTestSkipped("$site is not paired (tests/stack/pair-*.sh)");
            }
            $pairings[$site] = (string) file_get_contents($file);
        }
        $pairings['dead'] = Pairing::encode('http://dead.invalid/?threadcare=1', str_repeat('d', 64));
        $mailbox = 'proof-' . bin2hex(random_bytes(6)) . '@example.org';

        // the first visit: password, second factor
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
        foreach ($pairings as $name => $pairing) {
            self::assertSame(303, $this->post('?page=add', ['csrf' => $csrf, 'name' => $name, 'pairing' => $pairing])[0], $name);
        }
        self::assertSame(200, $this->post('?page=system&part=mail', [
            'csrf' => $csrf, 'to' => $mailbox, 'from' => 'threadcare@example.org', 'summary' => 'daily',
            'transport' => 'smtp', 'host' => 'mailpit', 'port' => '1025', 'security' => 'none',
        ])[0]);

        // nothing read yet, as far as ThreadCare knows: from here the cron address alone does the work
        array_map(unlink(...), glob(self::DATA . '/readings/*.json') ?: []);
        preg_match('#/(cron/[0-9a-f]{64})#', $this->get('?page=system&part=cron')[1], $cron);
        $this->cookies = [];
        $calls = 0;
        do {
            [$status, $answer] = $this->get($cron[1] ?? '');
            self::assertSame(200, $status, $answer);
        } while (preg_match('/left 0(, mail sent)?$/', trim($answer)) !== 1 && ++$calls < 10);
        // the mail may wait for a call that has less to read
        if (!str_contains($answer, 'mail sent')) {
            $answer = $this->get($cron[1] ?? '')[1];
        }
        self::assertStringContainsString('mail sent', $answer);

        $found = json_decode((string) file_get_contents('http://mailpit:8025/api/v1/search?query=' . rawurlencode("to:$mailbox")), true);
        self::assertIsArray($found);
        $subject = (string) ($found['messages'][0]['Subject'] ?? '');
        self::assertStringContainsString('of 7 sites with updates, 1 not current', $subject);

        // logged in again, with a recovery code in place of the app
        $this->post('?page=login', ['password' => self::PASSWORD]);
        $page = $this->get('')[1];
        self::assertStringContainsString('Second factor', $page);
        self::assertSame(303, $this->post('', ['csrf' => $this->csrf($page), 'code' => $recovery[0] ?? ''])[0]);
        $overview = $this->get('')[1];
        self::assertSame(count(self::SITES), substr_count($overview, 'data-state="Fresh"'));
        self::assertSame(1, substr_count($overview, 'data-state="Unreachable"'));
        self::assertStringNotContainsString('>Up to date</span></header>', $overview);
        self::assertStringContainsString('<h2>Installed</h2>', $this->get('?page=site&id=joomla6')[1]);

        // logged out, everything is closed
        $this->post('?page=logout', ['csrf' => $this->csrf($overview)]);
        self::assertSame(303, $this->get('?page=site&id=joomla6')[0]);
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
