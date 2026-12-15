<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use RuntimeException;

/** A package that cannot be read, or that is not what it says it is. The message says why; nothing of it was used. */
final class PackageException extends RuntimeException
{
}
