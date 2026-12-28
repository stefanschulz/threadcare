<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a run may be started by the rules (docs/PHASE3.md 2.2). A window that ends before it begins runs past midnight
 * and belongs to the day it begins on; one that ends when it begins lasts the whole day.
 */
final readonly class Window
{
    private const TIME = '/^([01]\d|2[0-3]):[0-5]\d$/D';

    /** @param list<int> $days 1 Monday to 7 Sunday */
    public function __construct(
        public array $days = [1, 2, 3, 4, 5, 6, 7],
        public string $from = '02:00',
        public string $to = '05:00',
    ) {
    }

    /** Null for what is not a window: nothing is started by guess. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data) || !is_array($data['days'] ?? null)) {
            return null;
        }
        $days = array_values(array_unique(array_filter($data['days'], static fn (mixed $d): bool => is_int($d) && $d >= 1 && $d <= 7)));
        sort($days);
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        if (!is_string($from) || !is_string($to) || preg_match(self::TIME, $from) !== 1 || preg_match(self::TIME, $to) !== 1) {
            return null;
        }

        return new self($days, $from, $to);
    }

    /** @return array{days: list<int>, from: string, to: string} */
    public function toArray(): array
    {
        return ['days' => $this->days, 'from' => $this->from, 'to' => $this->to];
    }

    /** Seconds it is open on one of its days. */
    public function length(): int
    {
        $minutes = static fn (string $time): int => (int) substr($time, 0, 2) * 60 + (int) substr($time, 3);

        return (($minutes($this->to) - $minutes($this->from) + 1439) % 1440 + 1) * 60;
    }

    public function contains(int $now, DateTimeZone $zone): bool
    {
        return $this->next($now, $zone) === $now;
    }

    /** When the window that is open now began; null while it is closed. */
    public function opened(int $now, DateTimeZone $zone): ?int
    {
        $today = (new DateTimeImmutable("@$now"))->setTimezone($zone)->setTime(0, 0);
        foreach ([$today->modify('-1 day'), $today] as $day) {
            if (!in_array((int) $day->format('N'), $this->days, true)) {
                continue;
            }
            $start = self::at($day, $this->from)->getTimestamp();
            $end = self::at($this->to > $this->from ? $day : $day->modify('+1 day'), $this->to)->getTimestamp();
            if ($now >= $start && $now < $end) {
                return $start;
            }
        }

        return null;
    }

    /** $now while the window is open, else when it opens next; null for a window without days. */
    public function next(int $now, DateTimeZone $zone): ?int
    {
        $today = (new DateTimeImmutable("@$now"))->setTimezone($zone)->setTime(0, 0);
        // yesterday's window can still be open, and the same weekday comes again after a week
        for ($i = -1; $i <= 7; $i++) {
            $day = $today->modify("$i days");
            if (!in_array((int) $day->format('N'), $this->days, true)) {
                continue;
            }
            $start = self::at($day, $this->from);
            $end = self::at($this->to > $this->from ? $day : $day->modify('+1 day'), $this->to);
            if ($now < $end->getTimestamp()) {
                return max($now, $start->getTimestamp());
            }
        }

        return null;
    }

    private static function at(DateTimeImmutable $day, string $time): DateTimeImmutable
    {
        return $day->setTime((int) substr($time, 0, 2), (int) substr($time, 3));
    }
}
