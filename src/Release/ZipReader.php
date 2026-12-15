<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * Reads a ZIP with zlib only, and distrusts it: every name is checked before anything is written (no `..`, no absolute path, no
 * backslash, no drive letter, no link), sizes are capped, an entry is checked against its CRC-32 when it is read. The central
 * directory at the end is followed, so a ZIP behind a stub reads when its offsets were written for the stub (ZipWriter's base).
 */
final class ZipReader
{
    public const int MAX_FILE = 67108864;
    public const int MAX_ENTRIES = 5000;
    public const int MAX_TOTAL = 134217728;

    /** @var array<string, ZipEntry> */
    private array $entries = [];

    private function __construct(private readonly string $bytes)
    {
    }

    public static function open(string $path): self
    {
        $size = @filesize($path);
        if ($size === false || !is_file($path)) {
            throw new PackageException("Cannot read the package: $path");
        }
        if ($size > self::MAX_FILE) {
            throw new PackageException('The package is larger than ' . self::MAX_FILE . ' bytes.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new PackageException("Cannot read the package: $path");
        }

        return self::fromBytes($bytes);
    }

    public static function fromBytes(string $bytes): self
    {
        $zip = new self($bytes);
        $zip->readDirectory();

        return $zip;
    }

    /** True for a name that stays inside the directory it is unpacked into. */
    public static function isSafeName(string $name): bool
    {
        if ($name === '' || strlen($name) > 255 || str_contains($name, "\0") || str_contains($name, '\\') || $name[0] === '/') {
            return false;
        }
        if (preg_match('#^[A-Za-z]:#', $name) === 1 || preg_match('#[\x00-\x1f]#', $name) === 1) {
            return false;
        }
        foreach (explode('/', rtrim($name, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, ZipEntry> the files (not the directories) by name */
    public function files(): array
    {
        return array_filter($this->entries, static fn (ZipEntry $e): bool => !$e->isDirectory());
    }

    public function find(string $name): ?ZipEntry
    {
        return $this->entries[$name] ?? null;
    }

    public function contents(ZipEntry $entry): string
    {
        $head = substr($this->bytes, $entry->offset, 30);
        if (strlen($head) < 30 || substr($head, 0, 4) !== pack('V', 0x04034b50)) {
            throw new PackageException("Damaged package: no local header for {$entry->name}");
        }
        /** @var array{n: int, e: int} $l */
        $l = unpack('vn/ve', substr($head, 26, 4));
        $start = $entry->offset + 30 + $l['n'] + $l['e'];
        $data = substr($this->bytes, $start, $entry->compressedSize);
        if (strlen($data) !== $entry->compressedSize) {
            throw new PackageException("Damaged package: {$entry->name} is cut off");
        }
        $text = $entry->method === 8 ? @gzinflate($data, $entry->size + 1) : $data;
        if ($text === false || strlen($text) !== $entry->size || crc32($text) !== $entry->crc) {
            throw new PackageException("Damaged package: {$entry->name} does not match its checksum");
        }

        return $text;
    }

    private function readDirectory(): void
    {
        $end = strrpos($this->bytes, pack('V', 0x06054b50));
        if ($end === false || strlen($this->bytes) - $end < 22) {
            throw new PackageException('Not a ZIP package: no end record.');
        }
        /** @var array{count: int, size: int, offset: int} $r */
        $r = unpack('x4/x2/x2/vcount/x2/Vsize/Voffset', substr($this->bytes, $end, 22));
        if ($r['count'] > self::MAX_ENTRIES) {
            throw new PackageException('The package holds too many entries.');
        }
        $p = $r['offset'];
        $total = 0;
        for ($i = 0; $i < $r['count']; $i++) {
            $c = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/vint/Vext/Voffset', substr($this->bytes, $p, 46));
            if ($c === false || $c['sig'] !== 0x02014b50) {
                throw new PackageException("Damaged package: central directory record $i");
            }
            $name = substr($this->bytes, $p + 46, $c['nlen']);
            $p += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
            $mode = ($c['ext'] >> 16) & 0xffff;
            if (!self::isSafeName($name)) {
                throw new PackageException('A name in the package leaves its directory: ' . addcslashes($name, "\0..\37"));
            }
            if (isset($this->entries[$name])) {
                throw new PackageException("Twice in the package: $name");
            }
            if (($c['flags'] & 1) !== 0 || ($c['method'] !== 0 && $c['method'] !== 8)) {
                throw new PackageException("Cannot read $name: encrypted or an unknown way of packing.");
            }
            if (($mode & 0170000) === 0120000) {
                throw new PackageException("A link in the package: $name");
            }
            if ($c['size'] > self::MAX_FILE || ($total += $c['size']) > self::MAX_TOTAL) {
                throw new PackageException('The package unpacks to more than it may.');
            }
            $this->entries[$name] = new ZipEntry($name, $c['method'], $c['crc'], $c['csize'], $c['size'], $c['offset'], $mode & 07777);
        }
    }
}
