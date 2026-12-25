<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Addresses;
use ThreadCare\Protocol\Job;

final class AddressesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function messages(): iterable
    {
        yield 'a key in the query' => ['Failed: https://vendor.example/get?id=4&dlid=SECRET', 'Failed: https://vendor.example/…'];
        yield 'a key appended without a query' => ['https://vendor.example&dlid=SECRET.', 'https://vendor.example/…'];
        yield 'a key in the path' => ['Von http://vendor.example:8080/SECRET/a.zip geladen', 'Von http://vendor.example:8080/… geladen'];
        yield 'a password in the address' => ['https://user:SECRET@vendor.example/a', 'https://vendor.example/…'];
        yield 'only a host' => ['See https://vendor.example/ or https://other.example.', 'See https://vendor.example or https://other.example.'];
        yield 'no address' => ['The package could not be downloaded.', 'The package could not be downloaded.'];
    }

    #[DataProvider('messages')]
    public function testLeavesOnlyTheHost(string $message, string $expected): void
    {
        self::assertSame($expected, Addresses::shorten($message));
    }

    public function testAJobKeepsNoKeyAlsoFromAnOlderConnector(): void
    {
        $job = new Job(str_repeat('a', 32), 'extension', 'x', '1.0', '1.1');
        $json = str_replace('"messages":[]', '"messages":["https://vendor.example/a?dlid=SECRET"]', $job->toJson());

        self::assertSame(['https://vendor.example/…'], Job::fromJson($json)->messages);
    }
}
