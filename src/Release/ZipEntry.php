<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/** One entry of the central directory of a ZIP. */
final readonly class ZipEntry
{
    public function __construct(
        public string $name,
        public int $method,
        public int $crc,
        public int $compressedSize,
        public int $size,
        public int $offset,
        public int $mode,
    ) {
    }

    public function isDirectory(): bool
    {
        return str_ends_with($this->name, '/');
    }
}
