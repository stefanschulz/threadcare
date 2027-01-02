<?php

declare(strict_types=1);

namespace ThreadCare\Core;

/** The version of ThreadCare. */
final class Version
{
    public const string CURRENT = '1.10.0-dev';

    /** The format of what is stored in data/. A release that changes it raises it; a program refuses data of a newer format. */
    public const int DATA_FORMAT = 1;
}
