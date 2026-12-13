<?php

declare(strict_types=1);

namespace ThreadCare\Auth;

use RuntimeException;

/**
 * The account of the web interface cannot be read or written, or a value is not acceptable.
 */
final class AccountException extends RuntimeException
{
}
