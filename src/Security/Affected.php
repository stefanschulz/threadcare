<?php

declare(strict_types=1);

namespace ThreadCare\Security;

use ThreadCare\Protocol\Component;

/** A finding that concerns a component of a site. */
final class Affected
{
    /**
     * @param bool $sure  false if the affected versions could not be read
     * @param bool $fixed whether the update the site offers leaves the affected versions
     */
    public function __construct(
        public readonly Finding $finding,
        public readonly Component $component,
        public readonly bool $sure,
        public readonly bool $fixed,
    ) {
    }
}
