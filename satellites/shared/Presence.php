<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/** The answer to the call "presence": how many editors and administrators were seen on the site of late. No names. */
final class Presence
{
    /** @var int people seen within the last $within seconds */
    public $active;
    /** @var int|null when one of them was seen last, by the clock of the site */
    public $last;
    /** @var int */
    public $within;

    public function __construct(int $active, ?int $last, int $within)
    {
        $this->active = $active;
        $this->last = $last;
        $this->within = $within;
    }

    public function toJson(): string
    {
        return (string) json_encode([
            'protocol' => Inventory::PROTOCOL, 'active' => $this->active, 'last' => $this->last, 'within' => $this->within,
        ]);
    }

    /**
     * Strict: what cannot be read must not count as "nobody there".
     *
     * @throws InvalidArgumentException
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['protocol'] ?? null) !== Inventory::PROTOCOL) {
            throw new InvalidArgumentException('Not an answer about who is at work.');
        }
        $active = $data['active'] ?? null;
        $last = $data['last'] ?? null;
        $within = $data['within'] ?? null;
        if (!is_int($active) || $active < 0 || ($last !== null && !is_int($last)) || !is_int($within) || $within <= 0) {
            throw new InvalidArgumentException('Not an answer about who is at work.');
        }

        return new self($active, $last, $within);
    }
}
