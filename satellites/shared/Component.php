<?php

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/** One thing on a site that has a version: the core, an extension or plugin, a theme, a translation. */
final class Component
{
    public const KINDS = ['core', 'extension', 'plugin', 'theme', 'translation'];

    /** @var string */
    public $kind;
    /** @var string */
    public $id;
    /** @var string */
    public $name;
    /** @var string */
    public $installed;
    /** @var string|null */
    public $offered;
    /** @var bool */
    public $enabled;

    public function __construct(string $kind, string $id, string $name, string $installed, ?string $offered, bool $enabled)
    {
        if (!in_array($kind, self::KINDS, true) || $id === '') {
            throw new InvalidArgumentException('Not a component: unknown kind or no id.');
        }
        // A system may still list the version that is installed. A translation is renewed under the same version.
        if ($offered !== null && $kind !== 'translation' && version_compare($offered, $installed, '<=')) {
            $offered = null;
        }
        $this->kind = $kind;
        $this->id = $id;
        $this->name = $name;
        $this->installed = $installed;
        $this->offered = $offered;
        $this->enabled = $enabled;
    }

    /**
     * @param mixed $data
     * @throws InvalidArgumentException
     */
    public static function fromArray($data): self
    {
        if (!is_array($data)) {
            throw new InvalidArgumentException('Not a component.');
        }
        foreach (['kind', 'id', 'name', 'installed'] as $key) {
            if (!is_string($data[$key] ?? null) || strlen($data[$key]) > 500) {
                throw new InvalidArgumentException("Component without a usable \"$key\".");
            }
        }
        $offered = $data['offered'] ?? null;
        if (($offered !== null && !is_string($offered)) || !is_bool($data['enabled'] ?? null)) {
            throw new InvalidArgumentException('Component with a wrong "offered" or "enabled".');
        }

        return new self($data['kind'], $data['id'], $data['name'], $data['installed'], $offered, $data['enabled']);
    }

    /** @return array{kind: string, id: string, name: string, installed: string, offered: string|null, enabled: bool} */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'id' => $this->id,
            'name' => $this->name,
            'installed' => $this->installed,
            'offered' => $this->offered,
            'enabled' => $this->enabled,
        ];
    }
}
