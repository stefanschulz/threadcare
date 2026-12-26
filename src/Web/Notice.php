<?php

declare(strict_types=1);

namespace ThreadCare\Web;

/**
 * What is said once after a form was sent, kept in the session until the next page shows it. Success fades there;
 * warnings and errors stay.
 */
final class Notice
{
    private const KINDS = ['ok', 'warning', 'error'];

    private function __construct(public readonly string $text, public readonly string $kind)
    {
    }

    public static function ok(string $text): self
    {
        return new self($text, 'ok');
    }

    /** Something was not done as asked, or needs a further step. */
    public static function warning(string $text): self
    {
        return new self($text, 'warning');
    }

    public static function error(string $text): self
    {
        return new self($text, 'error');
    }

    /** What a session holds. A text alone is how it was kept before the kinds: it was shown as success. */
    public static function fromSession(mixed $kept): self
    {
        if (is_array($kept) && is_string($kept['text'] ?? null)) {
            return new self($kept['text'], in_array($kept['kind'] ?? null, self::KINDS, true) ? $kept['kind'] : 'ok');
        }

        return self::ok(is_string($kept) ? $kept : '');
    }

    /** @return array{kind: string, text: string} */
    public function toSession(): array
    {
        return ['kind' => $this->kind, 'text' => $this->text];
    }

    public function html(): string
    {
        return Html::notice($this->text, $this->kind);
    }
}
