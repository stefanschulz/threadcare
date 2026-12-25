<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Update;

use PHPUnit\Framework\TestCase;
use ThreadCare\Update\NewestRelease;

final class NewestReleaseTest extends TestCase
{
    private string $data;

    protected function setUp(): void
    {
        $this->data = sys_get_temp_dir() . '/tc-newest-' . bin2hex(random_bytes(6));
        mkdir($this->data);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->data . '/*') ?: []);
        rmdir($this->data);
    }

    public function testAsksOnceADayAndKeepsWhatItKnowsWhenAnAnswerFails(): void
    {
        $asked = 0;
        $release = new NewestRelease($this->data);
        $answer = static function () use (&$asked): string {
            $asked++;

            return '{"tag_name":"v1.3.0"}';
        };

        $release->refresh(1_000_000, $answer);
        $release->refresh(1_000_100, $answer);
        $release->refresh(1_100_000, static fn (): bool => false);

        self::assertSame(1, $asked);
        self::assertSame('1.3.0', $release->newer('1.2.0'));
        self::assertNull($release->newer('1.3.0'));
    }

    public function testAsksAtOnceWhenToldTo(): void
    {
        $release = new NewestRelease($this->data);
        self::assertNull($release->askedAt());
        $release->refresh(1_000_000, static fn (): string => '{"tag_name":"v1.3.0"}');

        self::assertTrue($release->ask(1_000_100, static fn (): string => '{"tag_name":"v1.4.0"}'));
        self::assertFalse($release->ask(1_000_200, static fn (): bool => false));
        self::assertSame('1.4.0', $release->newer('1.3.0'));
        self::assertSame(1_000_100, $release->askedAt());
    }

    public function testTakesNothingThatIsNotAVersion(): void
    {
        $release = new NewestRelease($this->data);
        $release->refresh(1_000_000, static fn (): string => '{"tag_name":"v../../x"}');

        self::assertNull($release->newer('1.0.0'));
    }
}
