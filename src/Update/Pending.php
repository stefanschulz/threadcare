<?php

declare(strict_types=1);

namespace ThreadCare\Update;

use ThreadCare\Site\Reading;
use ThreadCare\Site\SiteState;

/** The pending updates of a site in a few words, as the command line and the web interface show them. */
final class Pending
{
    public static function summary(Reading $reading, int $now): string
    {
        $inventory = $reading->inventory;
        if ($inventory === null) {
            return '-';
        }
        $counts = [];
        $without = 0;
        foreach ($inventory->components as $component) {
            if ($component->offered !== null && !$component->obtainable) {
                $without++;
            } elseif ($component->offered !== null) {
                $kind = Classifier::classify($inventory->system, $component)->value;
                $counts[$kind] = ($counts[$kind] ?? 0) + 1;
            }
        }
        $parts = [];
        foreach (UpdateKind::cases() as $kind) {
            if (isset($counts[$kind->value])) {
                $parts[] = "{$counts[$kind->value]} $kind->value";
            }
        }
        if ($without > 0) {
            $parts[] = "$without without package";
        }
        $text = implode(', ', $parts);
        // only a fresh inventory of a complete check can say "up to date"
        if ($reading->state($now) !== SiteState::Fresh) {
            return $text === '' ? 'unknown' : "$text (old)";
        }
        if ($inventory->problems !== []) {
            return ($text === '' ? 'unknown' : $text) . ' (update check incomplete)';
        }

        return $text === '' ? 'up to date' : $text;
    }
}
