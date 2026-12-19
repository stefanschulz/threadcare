<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Protocol\Component;

/** One pending update of a site, and whether the site lets it be chosen. */
final readonly class Option
{
    /**
     * @param string $kind patch, minor, major or unknown, by {@see \ThreadCare\Update\Classifier}
     * @param string $why why it is not allowed
     */
    public function __construct(public Component $component, public string $kind, public bool $allowed, public string $why = 'The site does not allow this update.')
    {
    }

    /** The name the runs know it by. */
    public function key(): string
    {
        return $this->component->kind . ' ' . $this->component->id;
    }
}
