<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\ReplayStore;
use ThreadCare\Protocol\Signature;

final class SignatureTest extends TestCase
{
    private const URI = '/index.php?threadcare=inventory';
    private const NONCE = '0123456789abcdef01234567';
    private const NOW = 1800000000;
    /** Computed apart from this code (Python hmac): the format of the protocol must not change unnoticed. */
    private const VECTOR = 'bCt1cZn0k33NoZiYGTke27m-D3qsPfmoqdkTYv9Qpl8';

    private string $file;
    private string $secret;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/tc-replay-' . bin2hex(random_bytes(6));
        $this->secret = str_repeat('a', 64);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testTheVector(): void
    {
        self::assertSame(self::VECTOR, Signature::sign($this->secret, 'post', self::URI, self::NOW, self::NONCE, '{}'));
    }

    public function testAGoodRequestIsAcceptedOnce(): void
    {
        self::assertNull($this->verify());
        self::assertSame('replay', $this->verify());
    }

    public function testWhatIsRefused(): void
    {
        self::assertSame('signature', $this->verify(body: '{"x":1}'));
        self::assertSame('signature', $this->verify(uri: '/other'));
        self::assertSame('time', $this->verify(now: self::NOW + Signature::WINDOW + 1));
        self::assertSame('headers', $this->verify(nonce: 'short'));
        self::assertSame('headers', $this->verify(signature: ''));
    }

    public function testAStoreThatCannotBeWrittenRefuses(): void
    {
        $this->file = __FILE__ . '/no-directory';
        self::assertSame('replay', $this->verify());
    }

    private function verify(
        string $uri = self::URI,
        string $body = '{}',
        string $nonce = self::NONCE,
        string $signature = self::VECTOR,
        int $now = self::NOW,
    ): ?string {
        return Signature::verify(new ReplayStore($this->file), $this->secret, 'POST', $uri, $body, (string) self::NOW, $nonce, $signature, $now);
    }
}
