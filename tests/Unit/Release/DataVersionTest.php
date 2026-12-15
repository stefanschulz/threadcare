<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Core\Version;
use ThreadCare\Release\DataVersion;

final class DataVersionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-data-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testDataWithoutTheFileIsOfThePresentFormatAndGetsTheFile(): void
    {
        self::assertNull(DataVersion::guard($this->dir));

        $written = json_decode((string) file_get_contents($this->dir . '/version.json'), true);
        self::assertSame(['dataFormat' => Version::DATA_FORMAT, 'program' => Version::CURRENT], $written);
        self::assertSame([], glob($this->dir . '/*.tmp'));
    }

    public function testAnExistingFileIsNotRewritten(): void
    {
        $text = json_encode(['dataFormat' => Version::DATA_FORMAT, 'program' => '0.0.1']);
        file_put_contents($this->dir . '/version.json', $text);

        self::assertNull(DataVersion::guard($this->dir));
        self::assertSame($text, file_get_contents($this->dir . '/version.json'));
    }

    public function testDataOfANewerFormatIsRefusedAndLeftAlone(): void
    {
        $text = json_encode(['dataFormat' => Version::DATA_FORMAT + 1, 'program' => '9.0.0']);
        file_put_contents($this->dir . '/version.json', $text);

        $problem = DataVersion::guard($this->dir);

        self::assertNotNull($problem);
        self::assertStringContainsString('9.0.0', $problem);
        self::assertStringContainsString('newer release', $problem);
        self::assertSame($text, file_get_contents($this->dir . '/version.json'));
    }

    public function testAFileThatCannotBeReadStopsTheProgram(): void
    {
        foreach (['', 'nonsense', '{"dataFormat":"1"}', '{"dataFormat":0}', '[]'] as $text) {
            file_put_contents($this->dir . '/version.json', $text);
            self::assertNotNull(DataVersion::guard($this->dir), $text);
        }
    }

    public function testADirectoryThatDoesNotExistYetIsLeftToTheSetup(): void
    {
        $missing = $this->dir . '/not-yet';

        self::assertNull(DataVersion::guard($missing));
        self::assertDirectoryDoesNotExist($missing);
    }
}
