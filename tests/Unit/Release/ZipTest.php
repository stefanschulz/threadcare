<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\ZipReader;
use ThreadCare\Release\ZipWriter;

final class ZipTest extends TestCase
{
    private const TIME = 1767225600;

    public function testWhatIsWrittenIsReadBack(): void
    {
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('a.txt', str_repeat('hello ', 200));
        $writer->addFile('dir/b.bin', "\0\1\2");
        $writer->addFile('empty', '');
        $writer->addFile('bin/run', "#!/bin/sh\n", 0755);
        $zip = ZipReader::fromBytes($writer->bytes());

        self::assertSame(['a.txt', 'bin/run', 'dir/b.bin', 'empty'], $this->sorted(array_keys($zip->files())));
        self::assertSame(str_repeat('hello ', 200), $zip->contents($this->entry($zip, 'a.txt')));
        self::assertSame("\0\1\2", $zip->contents($this->entry($zip, 'dir/b.bin')));
        self::assertSame('', $zip->contents($this->entry($zip, 'empty')));
        self::assertSame(0755, $this->entry($zip, 'bin/run')->mode);
        self::assertSame(0644, $this->entry($zip, 'a.txt')->mode);
        self::assertSame(8, $this->entry($zip, 'a.txt')->method, 'text is packed');
        self::assertSame(0, $this->entry($zip, 'dir/b.bin')->method, 'what does not shrink is stored');
    }

    public function testTheSameInputGivesTheSameBytes(): void
    {
        $make = static function (): string {
            $w = new ZipWriter(self::TIME);
            $w->addFile('x', str_repeat('x', 1000));
            $w->addFile('y/z', 'zzz');

            return $w->bytes();
        };

        self::assertSame($make(), $make());
    }

    public function testTheSystemUnzipAcceptsIt(): void
    {
        if (trim((string) shell_exec('command -v unzip 2>/dev/null')) === '') {
            self::markTestSkipped('no unzip here');
        }
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('a/b.txt', str_repeat('line', 500));
        $file = tempnam(sys_get_temp_dir(), 'tcz');
        self::assertIsString($file);
        file_put_contents($file, $writer->bytes());
        exec('unzip -tq ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        unlink($file);

        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testAZipBehindAStubReadsWhenTheOffsetsAreShifted(): void
    {
        $stub = str_pad("<?php\n__halt_compiler();", 512, "\n");
        $writer = new ZipWriter(self::TIME, strlen($stub));
        $writer->addFile('one', 'first');
        $writer->addFile('two', str_repeat('second', 100));
        $zip = ZipReader::fromBytes($stub . $writer->bytes());

        self::assertSame('first', $zip->contents($this->entry($zip, 'one')));
        self::assertSame(str_repeat('second', 100), $zip->contents($this->entry($zip, 'two')));
    }

    public function testAZipBehindAStubWithoutTheShiftIsRefused(): void
    {
        $stub = str_pad("<?php\n__halt_compiler();", 512, "\n");
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('one', 'first');
        $this->expectException(PackageException::class);
        ZipReader::fromBytes($stub . $writer->bytes());
    }

    /** @return array<string, array{string}> */
    public static function unsafeNames(): array
    {
        return [
            'out of the directory' => ['../evil.php'],
            'out, deeper' => ['a/../../evil.php'],
            'absolute' => ['/etc/passwd'],
            'a backslash' => ['a\\b.php'],
            'a drive' => ['C:/x.php'],
            'a dot segment' => ['a/./b'],
            'an empty segment' => ['a//b'],
            'a null byte' => ["a\0b"],
            'a control character' => ["a\nb"],
            'nothing' => [''],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function testTheWriterRefusesAUnsafeName(string $name): void
    {
        $this->expectException(PackageException::class);
        (new ZipWriter(self::TIME))->addFile($name, 'x');
    }

    #[DataProvider('unsafeNames')]
    public function testTheReaderRefusesAUnsafeNameInAPackageAndReadsNothing(string $name): void
    {
        // a package made by hand: the writer would not make it
        $packed = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, crc32('x'), 1, 1, strlen($name), 0) . $name . 'x';
        $central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, crc32('x'), 1, 1, strlen($name), 0, 0, 0, 0, 0100644 << 16, 0) . $name;
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($central), strlen($packed), 0);

        $this->expectException(PackageException::class);
        ZipReader::fromBytes($packed . $central . $end);
    }

    public function testALinkInAPackageIsRefused(): void
    {
        $name = 'link';
        $packed = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, crc32('/etc'), 4, 4, strlen($name), 0) . $name . '/etc';
        $central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, crc32('/etc'), 4, 4, strlen($name), 0, 0, 0, 0, 0120777 << 16, 0) . $name;
        $end = pack('VvvvvVVv', 0x06054b50, 0, 0, 1, 1, strlen($central), strlen($packed), 0);

        $this->expectException(PackageException::class);
        $this->expectExceptionMessage('link');
        ZipReader::fromBytes($packed . $central . $end);
    }

    public function testADamagedEntryIsRefusedAtReading(): void
    {
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('f', 'some contents that are stored plainly, short');
        $bytes = $writer->bytes();
        $at = strpos($bytes, 'some contents');
        self::assertIsInt($at);
        $zip = ZipReader::fromBytes(substr_replace($bytes, 'SOME', $at, 4));

        $this->expectException(PackageException::class);
        $this->expectExceptionMessage('checksum');
        $zip->contents($this->entry($zip, 'f'));
    }

    public function testTwiceTheSameNameIsRefused(): void
    {
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('f', 'one');

        $this->expectException(PackageException::class);
        $writer->addFile('f', 'two');
    }

    public function testSomethingThatIsNoZipIsRefused(): void
    {
        $this->expectException(PackageException::class);
        ZipReader::fromBytes('<?php echo "not a zip";');
    }

    public function testAnEncryptedEntryIsRefused(): void
    {
        $writer = new ZipWriter(self::TIME);
        $writer->addFile('f', 'one');
        $bytes = $writer->bytes();
        $at = strpos($bytes, pack('V', 0x02014b50));
        self::assertIsInt($at);
        $bytes[$at + 8] = "\1"; // the flags of the first central record: bit 0, encrypted

        $this->expectException(PackageException::class);
        ZipReader::fromBytes($bytes);
    }

    private function entry(ZipReader $zip, string $name): \ThreadCare\Release\ZipEntry
    {
        $entry = $zip->find($name);
        self::assertNotNull($entry, $name);

        return $entry;
    }

    /**
     * @param list<string|int> $names
     * @return list<string|int>
     */
    private function sorted(array $names): array
    {
        sort($names, SORT_STRING);

        return $names;
    }
}
