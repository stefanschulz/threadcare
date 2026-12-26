<?php

declare(strict_types=1);

namespace ThreadCare\Security;

/** One vulnerability, with what each source that knows it says about it. */
final class Finding
{
    /**
     * @param string                                       $id      the CVE id, or the source's own where there is none
     * @param non-empty-list<array{source: string, entry: Entry}> $reports source is the name shown beside the finding
     */
    public function __construct(public readonly string $id, public readonly string $system, public readonly array $reports)
    {
    }

    /** @return non-empty-list<string> */
    public function sources(): array
    {
        return array_column($this->reports, 'source');
    }

    /** The highest of what the sources say. */
    public function score(): ?float
    {
        $scores = array_filter(array_map(static fn (array $report): ?float => $report['entry']->score, $this->reports), static fn (?float $score): bool => $score !== null);

        return $scores === [] ? null : max($scores);
    }
}
