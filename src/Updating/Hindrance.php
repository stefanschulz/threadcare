<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

/** Why nothing can be chosen for a site at all (docs/PHASE3C.md 2.1). */
enum Hindrance: string
{
    /** a run is going, or a failed one is not ticked off yet */
    case Blocked = 'blocked';
    /** the site has not been read, or has nothing pending */
    case Nothing = 'nothing';
    case OldConnector = 'connector';
    case NoBackup = 'backup';
}
