<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

/** What the rules do with one pending update. */
enum Verdict: string
{
    case Take = 'take';
    case Off = 'off';
    case Never = 'never';
    case ByHand = 'hand';
    case Major = 'major';
    case Minor = 'minor';
    case Unknown = 'unknown';
    case Site = 'site';
    case Refused = 'refused';
    case Young = 'young';
    /** It would send a secret in clear ({@see \ThreadCare\Site\Site::exposesPassword()}). */
    case Exposed = 'exposed';
}
