<?php

declare(strict_types=1);

namespace ThreadCare\Rules;

use RuntimeException;

final class TimingStore
{
    public function __construct(private readonly string $directory)
    {
    }

    public function load(): Timing
    {
        $data = is_file($this->file()) ? json_decode((string) file_get_contents($this->file()), true) : null;
        $data = is_array($data) ? $data : [];
        $zone = is_string($data['zone'] ?? null) && Timing::isZone($data['zone']) ? $data['zone'] : 'UTC';

        return new Timing($zone, Window::fromArray($data['window'] ?? null) ?? new Window());
    }

    public function save(Timing $timing): void
    {
        $json = json_encode(['zone' => $timing->zone, 'window' => $timing->window->toArray()], JSON_THROW_ON_ERROR);
        $temporary = $this->file() . '.tmp';
        if ((!is_dir($this->directory) && !@mkdir($this->directory, 0700, true) && !is_dir($this->directory))
            || file_put_contents($temporary, $json) === false || !rename($temporary, $this->file())) {
            throw new RuntimeException('Cannot write ' . $this->file() . '.');
        }
    }

    private function file(): string
    {
        return $this->directory . '/timing.json';
    }
}
