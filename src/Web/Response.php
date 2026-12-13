<?php

declare(strict_types=1);

namespace ThreadCare\Web;

/** An answer to a request. */
final class Response
{
    /** @param list<string> $headers header lines */
    public function __construct(public int $status, public array $headers, public string $body)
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
        return new self($this->status, [...$this->headers, $line], $this->body);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $line) {
            header($line, false);
        }
        echo $this->body;
    }
}
