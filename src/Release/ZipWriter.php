<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * Writes a ZIP in memory, the same bytes for the same input: the entries in the order they are added, one fixed time, the modes
 * given. It needs zlib only (the reference PHP has no zip extension, docs/PHASE4.md section 8, point 1). With a base the
 * offsets are written for a ZIP that starts behind that many bytes, as the single file of the installer has it (section 8, point 3).
 */
final class ZipWriter
{
    private string $local = '';
    private string $central = '';
    private int $count = 0;
    /** @var array<string, true> */
    private array $names = [];

    public function __construct(private readonly int $time, private readonly int $base = 0)
    {
    }

    public function addFile(string $name, string $data, int $mode = 0644): void
    {
        if (!ZipReader::isSafeName($name) || str_ends_with($name, '/')) {
            throw new PackageException("Not a name for a file in a package: $name");
        }
        if (isset($this->names[$name])) {
            throw new PackageException("Twice in a package: $name");
        }
        $this->names[$name] = true;

        $crc = crc32($data);
        $packed = $data === '' ? false : gzdeflate($data, 9);
        $method = 8;
        if ($packed === false || strlen($packed) >= strlen($data)) {
            [$packed, $method] = [$data, 0];
        }
        [$date, $time] = $this->dos();
        $offset = $this->base + strlen($this->local);
        $this->local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $time, $date, $crc, strlen($packed), strlen($data), strlen($name), 0)
            . $name . $packed;
        $this->central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            3 << 8 | 20,
            20,
            0,
            $method,
            $time,
            $date,
            $crc,
            strlen($packed),
            strlen($data),
            strlen($name),
            0,
            0,
            0,
            0,
            (0100000 | $mode) << 16,
            $offset,
        ) . $name;
        $this->count++;
    }

    public function bytes(): string
    {
        return $this->local . $this->central . pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $this->count,
            $this->count,
            strlen($this->central),
            $this->base + strlen($this->local),
            0,
        );
    }

    /** @return array{int, int} the DOS date and time of the fixed time (UTC, two seconds apart at best) */
    private function dos(): array
    {
        $t = getdate($this->time);
        $year = max(1980, $t['year']);

        return [($year - 1980) << 9 | $t['mon'] << 5 | $t['mday'], $t['hours'] << 11 | $t['minutes'] << 5 | $t['seconds'] >> 1];
    }
}
