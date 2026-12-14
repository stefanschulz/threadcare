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
        /** '' while nothing is chosen: such a site is not updated; "none" for updates without a backup */
        public string $backup = '',
        /** a text the front page must show; '' for none */
        public string $checkText = '',
    ) {
    }

    public function withBackup(string $backup): self
    {
        return new self($this->id, $this->name, $this->url, $this->secret, $backup, $this->checkText);
    }
}
