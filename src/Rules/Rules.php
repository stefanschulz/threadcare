<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

/** What ThreadCare may update by itself on one site (docs/PHASE3.md 2.1). Off until a person turns it on. */
final readonly class Rules
{
    public const WAIT_DAYS = 3;
    public const MOST_WAIT_DAYS = 90;

    /**
     * @param array<string, Mode> $components by "kind id", as a run names them
     * @param Window|null $window null: the window of the installation
     */
    public function __construct(
        public bool $on = false,
        public bool $minor = true,
        public int $waitDays = self::WAIT_DAYS,
        public array $components = [],
        public ?Window $window = null,
        public bool $securityNow = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'on' => $this->on,
            'minor' => $this->minor,
            'waitDays' => $this->waitDays,
            'components' => array_map(static fn (Mode $m): string => $m->value, $this->components),
            'window' => $this->window?->toArray(),
            'securityNow' => $this->securityNow,
        ];
    }

    /**
     * What is missing or not understood is the careful choice.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if ($data === []) {
            return new self();
        }
        $days = $data['waitDays'] ?? null;
        $components = [];
        foreach (is_array($data['components'] ?? null) ? $data['components'] : [] as $key => $mode) {
            $components[(string) $key] = (is_string($mode) ? Mode::tryFrom($mode) : null) ?? Mode::ByHand;
        }

        return new self(
            ($data['on'] ?? null) === true,
            ($data['minor'] ?? null) === true,
            is_int($days) && $days >= 0 && $days <= self::MOST_WAIT_DAYS ? $days : self::WAIT_DAYS,
            $components,
            // a window that is stored and not understood must not become the wider default: it never opens
            ($data['window'] ?? null) === null ? null : (Window::fromArray($data['window']) ?? new Window([])),
            ($data['securityNow'] ?? null) === true,
        );
    }
}
