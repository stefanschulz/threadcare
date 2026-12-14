<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

/** An exception for one component; it wins over the kind of the update (docs/PHASE3.md 2.1). */
enum Mode: string
{
    case Never = 'never';
    case ByHand = 'hand';
    case Automatic = 'automatic';
}
