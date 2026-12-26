<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Update\Classifier;

/**
 * What can be chosen for updating by hand on one site, and why not when it cannot (docs/PHASE3C.md 2.1). The page of
 * a site and the page of all sites ask this and nothing else.
 */
final readonly class Choice
{
    /**
     * @param Run|null $blocking the run that holds the site, if that is the hindrance
     * @param list<Option> $options every pending update, in the order of the inventory
     */
    private function __construct(public ?Hindrance $hindrance, public ?Run $blocking, public array $options)
    {
    }

    public static function of(Site $site, Reading $reading, ?Run $blocking): self
    {
        $inventory = $reading->inventory;
        $options = [];
        if ($inventory !== null) {
            foreach (array_filter($inventory->components, static fn (Component $c): bool => $c->offered !== null) as $c) {
                $kind = Classifier::classify($inventory->system, $c)->value;
                $options[] = $site->exposesPassword($inventory->system, $c->kind)
                    ? new Option($c, $kind, false, Site::CORE_NOT_OVER_HTTP)
                    : new Option($c, $kind, $inventory->allows !== null && Allows::permits($inventory->allows, $kind));
            }
        }
        $hindrance = match (true) {
            $blocking !== null => Hindrance::Blocked,
            $options === [] => Hindrance::Nothing,
            ($inventory->allows ?? null) === null => Hindrance::OldConnector,
            $site->backup === '' => Hindrance::NoBackup,
            default => null,
        };

        return new self($hindrance, $blocking, $options);
    }

    /** How many of the pending updates may be chosen; none while there is a hindrance. */
    public function free(): int
    {
        return $this->hindrance !== null ? 0 : count(array_filter($this->options, static fn (Option $o): bool => $o->allowed));
    }

    /**
     * What a person confirmed, "kind id offered" each, and the site no longer offers like that: a sentence that names it,
     * or null where everything is as it was confirmed.
     *
     * @param list<string> $confirmed
     */
    public static function changed(?Inventory $inventory, array $confirmed): ?string
    {
        $changed = [];
        foreach ($confirmed as $key) {
            $found = null;
            foreach ($inventory->components ?? [] as $c) {
                // an id may hold a space: the longest that fits is the component
                if (str_starts_with($key, "$c->kind $c->id ") && ($found === null || strlen($c->id) > strlen($found->id))) {
                    $found = $c;
                }
            }
            if ($found === null) {
                $changed[] = "\"$key\" is not offered like that any more";
                continue;
            }
            $was = substr($key, strlen("$found->kind $found->id "));
            if ($was !== $found->offered) {
                $changed[] = "$found->name was confirmed as $was and is " . ($found->offered === null ? 'no longer offered' : "now offered as $found->offered");
            }
        }

        return $changed === [] ? null : 'The offer changed since you confirmed it, so nothing was started: ' . implode('; ', $changed) . '.';
    }

    /** @param string $key a component, with or without the offered version */
    public function has(string $key): bool
    {
        foreach ($this->options as $option) {
            if ($option->key() === $key || $option->version() === $key) {
                return $this->hindrance === null && $option->allowed;
            }
        }

        return false;
    }
}
