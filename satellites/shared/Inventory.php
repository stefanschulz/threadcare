<?php

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/** The answer to the call "inventory" (docs/CONNECTOR.md). What comes from a site is not trusted: all of it is checked. */
final class Inventory
{
    public const PROTOCOL = 1;
    private const MAX_COMPONENTS = 5000;
    private const SYSTEMS = ['joomla', 'wordpress'];
    /** A path on the paired host and nothing else: never another host, never a query of its own choosing. */
    private const BACKEND = '#^/(?!/)[A-Za-z0-9._~/-]*admin-ajax\.php\?action=threadcare$#D';

    /** @var string */
    public $connector;
    /** @var string */
    public $system;
    /** @var string */
    public $version;
    /** @var string */
    public $php;
    /** @var int bytes, -1 for no limit */
    public $memoryLimit;
    /** @var int seconds, 0 for no limit */
    public $maxExecutionTime;
    /** @var list<Component> */
    public $components;
    /** @var int|null when the site last asked its update sources successfully */
    public $checkedAt;
    /** @var list<string> */
    public $problems;
    /** @var string|null path on the paired host at which the connector answers as part of the backend (WordPress) */
    public $backend;
    /** @var string|null what the site allows ({@see Allows}); null from a connector that cannot update */
    public $allows;
    /** @var bool|null whether the system still updates by itself; null if the connector does not say */
    public $automatic;

    /**
     * @param list<Component> $components
     * @param list<string> $problems
     */
    public function __construct(
        string $connector,
        string $system,
        string $version,
        string $php,
        int $memoryLimit,
        int $maxExecutionTime,
        array $components,
        ?int $checkedAt,
        array $problems,
        ?string $backend = null,
        ?string $allows = null,
        ?bool $automatic = null
    ) {
        if (!in_array($system, self::SYSTEMS, true)) {
            throw new InvalidArgumentException('Unknown system.');
        }
        $this->connector = $connector;
        $this->system = $system;
        $this->version = $version;
        $this->php = $php;
        $this->memoryLimit = $memoryLimit;
        $this->maxExecutionTime = $maxExecutionTime;
        $this->components = $components;
        $this->checkedAt = $checkedAt;
        $this->problems = array_map([Addresses::class, 'shorten'], $problems);
        $this->backend = $backend;
        $this->allows = $allows;
        $this->automatic = $automatic;
    }

    public function toJson(): string
    {
        $optional = ['backend' => $this->backend, 'allows' => $this->allows, 'automatic' => $this->automatic];

        return (string) json_encode(array_filter($optional, static function ($value): bool {
            return $value !== null;
        }) + [
            'protocol' => self::PROTOCOL,
            'connector' => $this->connector,
            'system' => $this->system,
            'version' => $this->version,
            'php' => $this->php,
            'memoryLimit' => $this->memoryLimit,
            'maxExecutionTime' => $this->maxExecutionTime,
            'components' => array_map(static function (Component $c): array {
                return $c->toArray();
            }, $this->components),
            'checkedAt' => $this->checkedAt,
            'problems' => $this->problems,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @throws InvalidArgumentException */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new InvalidArgumentException('The answer is not an inventory.');
        }
        if (($data['protocol'] ?? null) !== self::PROTOCOL) {
            throw new InvalidArgumentException('The connector speaks another version of the protocol.');
        }
        foreach (['connector', 'system', 'version', 'php'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                throw new InvalidArgumentException("Inventory without \"$key\".");
            }
        }
        $checkedAt = $data['checkedAt'] ?? null;
        $components = $data['components'] ?? null;
        $problems = $data['problems'] ?? null;
        if (
            !is_int($data['memoryLimit'] ?? null)
            || !is_int($data['maxExecutionTime'] ?? null)
            || ($checkedAt !== null && !is_int($checkedAt))
            || !is_array($components) || count($components) > self::MAX_COMPONENTS
            || !is_array($problems)
        ) {
            throw new InvalidArgumentException('Inventory with a wrong or missing field.');
        }
        $texts = [];
        foreach ($problems as $problem) {
            if (!is_string($problem)) {
                throw new InvalidArgumentException('A problem of the inventory is not a text.');
            }
            $texts[] = $problem;
        }

        // optional: an older connector names none, and what is not such a path is as good as none
        $backend = $data['backend'] ?? null;
        $backend = is_string($backend) && preg_match(self::BACKEND, $backend) === 1 ? $backend : null;

        // optional too; what is not one of the settings allows nothing
        $allows = $data['allows'] ?? null;
        $allows = $allows === null ? null : (in_array($allows, Allows::ALL, true) ? $allows : Allows::REPORT);
        $automatic = $data['automatic'] ?? null;

        return new self(
            $data['connector'],
            $data['system'],
            $data['version'],
            $data['php'],
            $data['memoryLimit'],
            $data['maxExecutionTime'],
            array_values(array_map([Component::class, 'fromArray'], $components)),
            $checkedAt,
            $texts,
            $backend,
            $allows,
            is_bool($automatic) ? $automatic : null
        );
    }
}
