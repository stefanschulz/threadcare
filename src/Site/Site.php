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

    /** Why Joomla's core is not updated on a site paired without https. */
    public const string CORE_NOT_OVER_HTTP = 'Joomla itself is not updated over http: the password for its extraction could be read on the way. Pair the site with its https address.';

    /**
     * Whether an update of this component would send a secret in clear: the update of Joomla's core hands ThreadCare the password
     * of Joomla's extractor, which only that password protects.
     */
    public function exposesPassword(string $system, string $kind): bool
    {
        return $system === 'joomla' && $kind === 'core' && stripos($this->url, 'http://') === 0;
    }

    public function withBackup(string $backup): self
    {
        return new self($this->id, $this->name, $this->url, $this->secret, $backup, $this->checkText);
    }
}
