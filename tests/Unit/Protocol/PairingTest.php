<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Pairing;

final class PairingTest extends TestCase
{
    public function testTheStringCarriesAddressAndSecret(): void
    {
        $secret = Pairing::secret();
        $decoded = Pairing::decode(' ' . Pairing::encode('https://example.org/index.php?threadcare=1', $secret) . "\n");

        self::assertSame('https://example.org/index.php?threadcare=1', $decoded['url']);
        self::assertSame($secret, $decoded['secret']);
        self::assertSame(Pairing::fingerprint($secret), $decoded['fingerprint']);
    }

    /** @return iterable<string, array{string}> */
    public static function bad(): iterable
    {
        yield 'other program' => ['ts1:abc'];
        yield 'damaged' => ['tc1:%%%'];
        yield 'truncated' => [substr(Pairing::encode('https://example.org/', str_repeat('b', 64)), 0, -12)];
    }

    #[DataProvider('bad')]
    public function testABadStringIsRefused(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pairing::decode($text);
    }

    public function testAnAddressWithAPasswordIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Pairing::encode('https://user:pw@example.org/', str_repeat('b', 64));
    }
}
