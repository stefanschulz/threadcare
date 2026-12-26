<?php

declare(strict_types=1);

namespace ThreadCare\Security;

/**
 * Where known vulnerabilities come from. A source only fetches pages; what is kept, when it is asked again and how several
 * sources add up is {@see Vulnerabilities}. A request never says anything about the sites.
 */
interface Source
{
    /** Short and fit for a file name; it must not change. */
    public function key(): string;

    /** As it is named beside a finding. */
    public function name(): string;

    /** Seconds the service wants between two requests. */
    public function pause(): int;

    /** "joomla" or "wordpress". */
    public function system(): string;

    /**
     * One page, counted from 0, of all entries, or of those changed since $since. Null if the source did not answer as it
     * should; an empty list once there is nothing more.
     *
     * @return array{entries: list<Entry>, more: bool, pages?: int}|null pages: how many there are, where the source says
     */
    public function page(int $page, ?int $since): ?array;
}
