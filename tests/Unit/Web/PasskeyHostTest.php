<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Web;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Auth\PasskeyException;
use ThreadCare\Web\PasskeyHost;
use ThreadCare\Web\Request;

final class PasskeyHostTest extends TestCase
{
    /** @return iterable<string, array{string, bool, string, string}> */
    public static function usable(): iterable
    {
        yield 'https' => ['care.example.org', true, 'care.example.org', 'https://care.example.org'];
        yield 'capitals and the usual port' => ['Care.Example.org:443', true, 'care.example.org', 'https://care.example.org'];
        yield 'another port' => ['care.example.org:8443', true, 'care.example.org', 'https://care.example.org:8443'];
        yield 'localhost without https' => ['localhost:8700', false, 'localhost', 'http://localhost:8700'];
    }

    #[DataProvider('usable')]
    public function testTheNameAndTheOriginComeFromTheRequest(string $host, bool $https, string $rpId, string $origin): void
    {
        $found = PasskeyHost::fromRequest(self::request($host, $https));

        self::assertSame([$rpId, $origin], [$found->rpId, $found->origin]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function unusable(): iterable
    {
        yield 'no https' => ['care.example.org', false];
        yield 'an address' => ['192.0.2.7', true];
        yield 'an address of version 6' => ['[2001:db8::1]', true];
        yield 'no name' => ['', true];
        yield 'more than a name' => ['care.example.org/elsewhere', true];
    }

    #[DataProvider('unusable')]
    public function testWherePasskeysCannotBeUsed(string $host, bool $https): void
    {
        $this->expectException(PasskeyException::class);

        PasskeyHost::fromRequest(self::request($host, $https));
    }

    private static function request(string $host, bool $https): Request
    {
        return new Request('GET', headers: ['host' => $host], https: $https);
    }
}
