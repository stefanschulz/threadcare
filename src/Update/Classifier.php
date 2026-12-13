<?php

declare(strict_types=1);

namespace ThreadCare\Update;

use ThreadCare\Protocol\Classification;
use ThreadCare\Protocol\Component;

/** How big a step an offered update is: the rule the connectors use too, as a type of the application. */
final class Classifier
{
    public static function classify(string $system, Component $component): UpdateKind
    {
        return UpdateKind::from(Classification::of($system, $component));
    }
}
