<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;

/** An answer to a request. */
final class Response
{
    /** @param list<string> $headers header lines */
    public function __construct(public int $status, public array $headers, public string $body, public ?Closure $after = null)
    {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, ['Content-Type: text/html; charset=utf-8'], $body);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($status, ['Content-Type: text/plain; charset=utf-8'], $body);
    }

    public static function redirect(string $location): self
    {
        return new self(303, ["Location: $location"], '');
    }

    public function withHeader(string $line): self
    {
        return new self($this->status, [...$this->headers, $line], $this->body, $this->after);
    }

    /** Work that the caller need not wait for. */
    public function then(Closure $work): self
    {
        return new self($this->status, $this->headers, $this->body, $work);
    }

    /**
     * PHP-FPM and LiteSpeed can close the answer and go on; elsewhere the work is done first and the caller waits.
     */
    public function send(): void
    {
        $finish = null;
        foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $function) {
            $finish ??= function_exists($function) ? $function : null;
        }
        if ($this->after !== null && $finish === null) {
            ($this->after)();
        }
        http_response_code($this->status);
        foreach ($this->headers as $line) {
            header($line, false);
        }
        echo $this->body;
        if ($this->after !== null && $finish !== null) {
            $finish();
            ($this->after)();
        }
    }
}
