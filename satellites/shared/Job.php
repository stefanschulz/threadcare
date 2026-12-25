<?php

/* Part of ThreadCare, GPL-3.0-or-later. PHP 7.4 syntax only. */

declare(strict_types=1);

namespace ThreadCare\Protocol;

use InvalidArgumentException;

/**
 * One update of one component: what was asked, and how far it is. The site keeps it, and the calls "update" and "status"
 * are answered with it (docs/CONNECTOR.md).
 */
final class Job
{
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const FAILED = 'failed';
    /** Nothing was changed: the site does not allow it, or the offer is another one, or the site is not fit for it. */
    public const REFUSED = 'refused';
    public const STATES = [self::RUNNING, self::DONE, self::FAILED, self::REFUSED];
    private const MAX_MESSAGES = 50;

    /** @var string */
    public $id;
    /** @var string */
    public $kind;
    /** @var string */
    public $component;
    /** @var string the installed version the update starts from */
    public $from;
    /** @var string the offered version it is meant to reach */
    public $to;
    /** @var string */
    public $state = self::RUNNING;
    /** @var string what is being done, for a job of several steps */
    public $step = '';
    /** @var int by the clock of the site */
    public $started = 0;
    /** @var int|null */
    public $finished;
    /** @var string|null the installed version, read again at the end */
    public $version;
    /** @var list<string> */
    public $messages = [];
    /** @var array<string, string> what a job of several steps hands to the next one and to ThreadCare; secrets go with the end */
    public $handover = [];

    /** @throws InvalidArgumentException */
    public function __construct(string $id, string $kind, string $component, string $from, string $to)
    {
        if (!self::isId($id)) {
            throw new InvalidArgumentException('Not a job id.');
        }
        if (!in_array($kind, Component::KINDS, true) || $component === '' || strlen($component) > 500 || strlen($from) > 500 || strlen($to) > 500) {
            throw new InvalidArgumentException('Not a component to update.');
        }
        $this->id = $id;
        $this->kind = $kind;
        $this->component = $component;
        $this->from = $from;
        $this->to = $to;
    }

    /** @param mixed $id */
    public static function isId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $id) === 1;
    }

    /** Ends the job. */
    public function end(string $state, int $now, ?string $version = null): void
    {
        $this->state = $state;
        $this->finished = $now;
        $this->version = $version;
        $this->handover = [];
    }

    /** Keeps a message of an updater, cut to what can be sent. */
    /**
     * Whether the update brought what was offered. The system asks its update server again when it installs, so what
     * arrives can be newer than what was offered; that counts, and is said.
     */
    public function reached(string $installed): bool
    {
        if ($installed === '' || version_compare($installed, $this->to, '<')) {
            return false;
        }
        if (version_compare($installed, $this->to, '>')) {
            $this->say("Installed $installed, which is newer than the $this->to that was offered.");
        }

        return true;
    }

    public function say(string $message): void
    {
        if (count($this->messages) < self::MAX_MESSAGES) {
            $this->messages[] = substr(Addresses::shorten($message), 0, 500);
        }
    }

    public function toJson(): string
    {
        return (string) json_encode(array_merge([
            'protocol' => Inventory::PROTOCOL,
            'job' => $this->id,
            'kind' => $this->kind,
            'id' => $this->component,
            'from' => $this->from,
            'to' => $this->to,
            'state' => $this->state,
            'step' => $this->step,
            'started' => $this->started,
            'finished' => $this->finished,
            'version' => $this->version,
            'messages' => $this->messages,
        ], $this->handover === [] ? [] : ['handover' => $this->handover]), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @throws InvalidArgumentException */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['protocol'] ?? null) !== Inventory::PROTOCOL) {
            throw new InvalidArgumentException('The answer is not a job.');
        }
        foreach (['job', 'kind', 'id', 'from', 'to', 'state', 'step'] as $key) {
            if (!is_string($data[$key] ?? null) || strlen($data[$key]) > 500) {
                throw new InvalidArgumentException("Job without a usable \"$key\".");
            }
        }
        $finished = $data['finished'] ?? null;
        $version = $data['version'] ?? null;
        $messages = $data['messages'] ?? null;
        if (
            !in_array($data['state'], self::STATES, true) || !is_int($data['started'] ?? null)
            || ($finished !== null && !is_int($finished)) || ($version !== null && !is_string($version))
            || !is_array($messages) || count($messages) > self::MAX_MESSAGES
        ) {
            throw new InvalidArgumentException('Job with a wrong or missing field.');
        }
        $job = new self($data['job'], $data['kind'], $data['id'], $data['from'], $data['to']);
        $job->state = $data['state'];
        $job->step = $data['step'];
        $job->started = $data['started'];
        $job->finished = $finished;
        $job->version = $version;
        foreach ($messages as $message) {
            if (!is_string($message)) {
                throw new InvalidArgumentException('A message of the job is not a text.');
            }
            $job->say($message);
        }

        $handover = $data['handover'] ?? [];
        if (!is_array($handover) || array_filter($handover, 'is_string') !== $handover) {
            throw new InvalidArgumentException('Job with a wrong "handover".');
        }
        $job->handover = $handover;

        return $job;
    }
}
