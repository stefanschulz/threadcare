<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Protocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\Presence;

final class PresenceTest extends TestCase
{
    public function testTheCallAndItsAnswerAreRead(): void
    {
        self::assertSame(Call::PRESENCE, Call::fromJson('{"call":"presence"}')?->name);

        $presence = Presence::fromJson((new Presence(2, 1798450000, 900))->toJson());
        self::assertSame([2, 1798450000, 900], [$presence->active, $presence->last, $presence->within]);

        self::assertNull(Presence::fromJson('{"protocol":1,"active":0,"last":null,"within":900}')->last);
    }

    /** What is no such answer must never read as "nobody there". */
    #[DataProvider('garbage')]
    public function testAnythingElseIsRefused(string $json): void
    {
        $this->expectException(InvalidArgumentException::class);
        Presence::fromJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function garbage(): iterable
    {
        yield 'a page' => ['<html></html>'];
        yield 'another protocol' => ['{"protocol":2,"active":0,"last":null,"within":900}'];
        yield 'no count' => ['{"protocol":1,"last":null,"within":900}'];
        yield 'a negative count' => ['{"protocol":1,"active":-1,"last":null,"within":900}'];
        yield 'a count in words' => ['{"protocol":1,"active":"0","last":null,"within":900}'];
        yield 'no window' => ['{"protocol":1,"active":0,"last":null}'];
        yield 'a time in words' => ['{"protocol":1,"active":1,"last":"now","within":900}'];
    }
}
