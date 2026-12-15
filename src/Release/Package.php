<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/** A built release: the bytes of the ZIP, its manifest and the SHA-256 of the bytes (what the release page shows). */
final readonly class Package
{
    public function __construct(public Manifest $manifest, public string $bytes, public string $sha256)
    {
    }

    public function fileName(): string
    {
        return 'threadcare-' . $this->manifest->version . '.zip';
    }
}
