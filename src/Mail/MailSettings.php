<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

use InvalidArgumentException;
use RuntimeException;

/** Where mails go and how, in data/mail.json (holds the SMTP password). */
final readonly class MailSettings
{
    public const TRANSPORTS = ['mail', 'smtp'];
    /** "starttls" switches to TLS on the plain port (587), "tls" speaks it from the start (465). */
    public const SECURITY = ['starttls', 'tls', 'none'];
    public const SUMMARIES = ['daily', 'weekly'];

    /** @throws InvalidArgumentException with a message for the person who typed it */
    public function __construct(
        public string $to,
        public string $from,
        public string $transport = 'mail',
        public string $host = '',
        public int $port = 587,
        public string $security = 'starttls',
        public string $user = '',
        #[\SensitiveParameter] public string $password = '',
        public string $summary = 'weekly',
    ) {
        foreach ([$to, $from] as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                throw new InvalidArgumentException('Give one mail address as recipient and one as sender.');
            }
        }
        if (!in_array($transport, self::TRANSPORTS, true) || !in_array($security, self::SECURITY, true) || !in_array($summary, self::SUMMARIES, true)) {
            throw new InvalidArgumentException('Unknown choice.');
        }
        if ($transport === 'smtp' && (preg_match('/^[A-Za-z0-9._-]+$/D', $host) !== 1 || $port < 1 || $port > 65535)) {
            throw new InvalidArgumentException('SMTP needs a host name and a port.');
        }
        if ($security === 'none' && $user !== '') {
            throw new InvalidArgumentException('A password is not sent over an unencrypted connection: choose STARTTLS or TLS.');
        }
    }

    /** Null if mail is not set up (or the file does not make sense). */
    public static function load(string $data): ?self
    {
        $file = "$data/mail.json";
        $values = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($values)) {
            return null;
        }
        $text = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
        try {
            return new self(
                $text('to'),
                $text('from'),
                $text('transport'),
                $text('host'),
                is_int($values['port'] ?? null) ? $values['port'] : 0,
                $text('security'),
                $text('user'),
                $text('password'),
                $text('summary'),
            );
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function save(string $data): void
    {
        $file = "$data/mail.json";
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(get_object_vars($this), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($temporary, '') === false || !chmod($temporary, 0600)
            || file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $file)
        ) {
            @unlink($temporary);

            throw new RuntimeException('Cannot write the mail settings.');
        }
    }
}
