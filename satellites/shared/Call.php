<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/** The body of a request: {"call":"inventory"}, "update" with what to update, "status" of a job, or "presence". */
final class Call
{
    public const INVENTORY = 'inventory';
    public const UPDATE = 'update';
    public const STATUS = 'status';
    public const PRESENCE = 'presence';

    /** @var string */
    public $name;
    /** @var string|null for "status" */
    public $jobId;
    /** @var Job|null for "update": the job as asked for */
    public $job;

    private function __construct(string $name, ?string $jobId, ?Job $job)
    {
        $this->name = $name;
        $this->jobId = $jobId;
        $this->job = $job;
    }

    /** Null for what is no call of this protocol: a connector answers it as if it were not there. */
    public static function fromJson(string $body): ?self
    {
        $data = json_decode($body, true);
        $name = is_array($data) ? ($data['call'] ?? null) : null;
        if ($name === self::INVENTORY || $name === self::PRESENCE) {
            return new self($name, null, null);
        }
        if ($name === self::STATUS) {
            return Job::isId($data['job'] ?? null) ? new self($name, $data['job'], null) : null;
        }
        if ($name !== self::UPDATE) {
            return null;
        }
        foreach (['job', 'kind', 'id', 'from', 'to'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return null;
            }
        }
        try {
            return new self($name, $data['job'], new Job($data['job'], $data['kind'], $data['id'], $data['from'], $data['to']));
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }

    public static function update(Job $job): string
    {
        return (string) json_encode([
            'call' => self::UPDATE, 'job' => $job->id, 'kind' => $job->kind, 'id' => $job->component, 'from' => $job->from, 'to' => $job->to,
        ], JSON_UNESCAPED_SLASHES);
    }

    public static function status(string $jobId): string
    {
        return (string) json_encode(['call' => self::STATUS, 'job' => $jobId]);
    }
}
