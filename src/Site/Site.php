<?php

declare(strict_types=1);

namespace ThreadCare\Site;

/** A paired site. */
final readonly class Site
{
    public function __construct(
        public string $id,
        public string $name,
        public string $url,
        #[\SensitiveParameter] public string $secret,
    ) {
    }
}
