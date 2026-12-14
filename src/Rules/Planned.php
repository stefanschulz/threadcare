<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

use ThreadCare\Protocol\Component;

final readonly class Planned
{
    /** @param int|null $from for {@see Verdict::Young}: when the waiting time is over */
    public function __construct(
        public Component $component,
        public Verdict $verdict,
        public ?int $from = null,
    ) {
    }
}
