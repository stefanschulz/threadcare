<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Release\Check;
use ThreadCare\Release\Preflight;

final class PreflightTest extends TestCase
{
    private const HOME = '/srv/threadcare';
    private const DATA = '/srv/threadcare/data';

    public function testAGoodHostPassesEveryCheck(): void
    {
        $checks = Preflight::run($this->facts(), self::HOME, self::DATA);

        self::assertTrue(Preflight::ready($checks));
        foreach ($checks as $check) {
            self::assertSame(Check::OK, $check->status, $check->name . ': ' . $check->found);
            self::assertSame('', $check->advice);
        }
    }

    public function testAnOldPhpFails(): void
    {
        $check = $this->find($this->facts(['php' => '8.3.9']), 'PHP');

        self::assertSame(Check::FAILURE, $check->status);
        self::assertSame('8.3.9', $check->found);
        self::assertStringContainsString('8.4.0', $check->advice);
    }

    public function testAMissingExtensionFailsAndNamesTheExtension(): void
    {
        foreach (Preflight::EXTENSIONS as $extension) {
            $facts = $this->facts(['extensions' => array_values(array_diff(['json', 'mbstring', 'openssl', 'zlib', 'core'], [$extension]))]);
            $checks = Preflight::run($facts, self::HOME, self::DATA);

            self::assertSame(Check::FAILURE, $this->find($facts, "Extension $extension")->status);
            self::assertFalse(Preflight::ready($checks), $extension);
        }
    }

    public function testNoWayToReachTheSitesFails(): void
    {
        $off = $this->find($this->facts(['ini' => ['allow_url_fopen' => '0']]), 'Reaching the sites');
        $noHttps = $this->find($this->facts(['wrappers' => ['file', 'http']]), 'Reaching the sites');

        self::assertSame(Check::FAILURE, $off->status);
        self::assertStringContainsString('allow_url_fopen is off', $off->found);
        self::assertSame(Check::FAILURE, $noHttps->status);
        self::assertStringContainsString('no https', $noHttps->found);
    }

    public function testADirectoryThatCannotBeWrittenFails(): void
    {
        $home = $this->find($this->facts(['writable' => [self::HOME => false, self::DATA => true]]), 'Home');
        $data = $this->find($this->facts(['writable' => [self::HOME => true, self::DATA => false]]), 'Data');
        $missing = $this->find($this->facts(['writable' => [self::HOME => true, self::DATA => false], 'existing' => [self::HOME => true, self::DATA => false]]), 'Data');

        self::assertSame(Check::FAILURE, $home->status);
        self::assertStringContainsString('not writable', $home->found);
        self::assertSame(Check::FAILURE, $data->status);
        self::assertStringContainsString('does not exist and cannot be made', $missing->found);
    }

    public function testADataDirectoryThatIsStillToBeMadeIsFineWhenItsParentIsWritable(): void
    {
        $data = $this->find($this->facts(['existing' => [self::HOME => true, self::DATA => false]]), 'Data');

        self::assertSame(Check::OK, $data->status);
        self::assertStringContainsString('made when needed', $data->found);
    }

    public function testOpenBasedirMustContainTheHomeAndTheData(): void
    {
        self::assertSame(Check::OK, $this->find($this->facts(['ini' => ['open_basedir' => '/tmp:/srv/threadcare']]), 'open_basedir')->status);
        self::assertSame(Check::FAILURE, $this->find($this->facts(['ini' => ['open_basedir' => '/tmp:/srv/other']]), 'open_basedir')->status);
        self::assertSame(Check::FAILURE, $this->find($this->facts(['ini' => ['open_basedir' => '/srv/threadcare-x']]), 'open_basedir')->status, 'a longer name is not the same directory');
        self::assertSame(Check::OK, $this->find($this->facts(['ini' => ['open_basedir' => '']]), 'open_basedir')->status);
    }

    public function testLittleRoomAndUnknownRoomWarnButDoNotStop(): void
    {
        $little = Preflight::run($this->facts(['free' => 1048576]), self::HOME, self::DATA);
        $unknown = Preflight::run($this->facts(['free' => null]), self::HOME, self::DATA);

        self::assertSame(Check::WARNING, $this->pick($little, 'Free space')->status);
        self::assertSame(Check::WARNING, $this->pick($unknown, 'Free space')->status);
        self::assertTrue(Preflight::ready($little));
        self::assertTrue(Preflight::ready($unknown));
    }

    public function testShortTimeLittleMemoryAndASmallUploadWarn(): void
    {
        $facts = $this->facts(['ini' => ['max_execution_time' => '5', 'memory_limit' => '32M', 'upload_max_filesize' => '512K', 'post_max_size' => '8M']]);
        $checks = Preflight::run($facts, self::HOME, self::DATA);

        self::assertSame(Check::WARNING, $this->pick($checks, 'Time per request')->status);
        self::assertSame(Check::WARNING, $this->pick($checks, 'Memory')->status);
        self::assertSame(Check::WARNING, $this->pick($checks, 'Upload of a release')->status);
        self::assertTrue(Preflight::ready($checks), 'warnings do not stop');
    }

    public function testNoLimitsAreFine(): void
    {
        $facts = $this->facts(['ini' => ['max_execution_time' => '0', 'memory_limit' => '-1']]);
        $checks = Preflight::run($facts, self::HOME, self::DATA);

        self::assertSame(Check::OK, $this->pick($checks, 'Time per request')->status);
        self::assertSame(Check::OK, $this->pick($checks, 'Memory')->status);
    }

    public function testSizesAreReadAsPhpIniWritesThem(): void
    {
        self::assertSame(-1, Preflight::bytes('-1'));
        self::assertSame(-1, Preflight::bytes(''));
        self::assertSame(2 * 1048576, Preflight::bytes('2M'));
        self::assertSame(1073741824, Preflight::bytes('1G'));
        self::assertSame(512 * 1024, Preflight::bytes('512k'));
        self::assertSame(1234, Preflight::bytes('1234'));
    }

    public function testThisHostIsRead(): void
    {
        $facts = Preflight::facts(sys_get_temp_dir(), sys_get_temp_dir() . '/threadcare-not-there');
        $checks = Preflight::run($facts, sys_get_temp_dir(), sys_get_temp_dir() . '/threadcare-not-there');

        self::assertSame(PHP_VERSION, $facts['php']);
        self::assertSame(Check::OK, $this->pick($checks, 'PHP')->status, 'the tests run on a PHP that ThreadCare needs');
        self::assertTrue(Preflight::ready($checks));
    }

    public function testUnderOpenBasedirOnlyWhatLiesInsideIsLookedAt(): void
    {
        $allowed = implode(PATH_SEPARATOR, ['/srv/site/public_html', '/srv/site/private/', '/tmp']);

        self::assertTrue(Preflight::mayLook('/srv/site/private/threadcare-home', $allowed));
        self::assertTrue(Preflight::mayLook('/srv/site/public_html', $allowed));
        self::assertFalse(Preflight::mayLook('/srv/site', $allowed));
        self::assertFalse(Preflight::mayLook('/srv/site/public_html_old', $allowed));
        self::assertTrue(Preflight::mayLook('/anywhere', ''));
    }

    /**
     * @param array<string, mixed> $override
     * @return array{php: string, extensions: list<string>, wrappers: list<string>, ini: array<string, string|false>, free: int|null, writable: array<string, bool>, existing: array<string, bool>}
     */
    private function facts(array $override = []): array
    {
        $facts = [
            'php' => '8.4.1',
            'extensions' => ['core', 'json', 'mbstring', 'openssl', 'zlib'],
            'wrappers' => ['https', 'http', 'file'],
            'ini' => ['allow_url_fopen' => '1', 'max_execution_time' => '30', 'memory_limit' => '128M', 'open_basedir' => '', 'upload_max_filesize' => '2M', 'post_max_size' => '8M'],
            'free' => 500 * 1048576,
            'writable' => [self::HOME => true, self::DATA => true],
            'existing' => [self::HOME => true, self::DATA => true],
        ];
        foreach ($override as $key => $value) {
            $facts[$key] = is_array($value) && $key === 'ini' ? $value + $facts['ini'] : $value;
        }

        return $facts; // @phpstan-ignore return.type
    }

    /** @param array<string, mixed> $facts */
    private function find(array $facts, string $name): Check
    {
        return $this->pick(Preflight::run($facts, self::HOME, self::DATA), $name); // @phpstan-ignore argument.type
    }

    /** @param list<Check> $checks */
    private function pick(array $checks, string $name): Check
    {
        foreach ($checks as $check) {
            if ($check->name === $name) {
                return $check;
            }
        }
        self::fail("No check called $name");
    }
}
