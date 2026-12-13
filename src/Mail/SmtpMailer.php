<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

use Closure;

/** As much SMTP as one mail to one address needs. Certificates are checked (the default of PHP). */
final class SmtpMailer implements Mailer
{
    /** @var Closure(string, int): (resource|false) */
    private readonly Closure $connect;

    /** @param Closure(string, int): (resource|false)|null $connect for tests: opens the connection */
    public function __construct(private readonly MailSettings $settings, private readonly int $timeout = 20, ?Closure $connect = null)
    {
        $this->connect = $connect ?? static fn (string $address, int $timeout) => @stream_socket_client($address, $code, $message, $timeout);
    }

    public function send(string $subject, string $text): void
    {
        $s = $this->settings;
        $stream = ($this->connect)(($s->security === 'tls' ? 'tls' : 'tcp') . "://$s->host:$s->port", $this->timeout);
        if ($stream === false) {
            throw new MailFailed("No connection to $s->host:$s->port.");
        }
        try {
            stream_set_timeout($stream, $this->timeout);
            $this->expect($stream, null, 220, 'the greeting');
            $name = (string) preg_replace('/[^A-Za-z0-9.-]/', '', (string) gethostname()) ?: 'localhost';
            $this->expect($stream, "EHLO $name", 250, 'EHLO');
            if ($s->security === 'starttls') {
                $this->expect($stream, 'STARTTLS', 220, 'STARTTLS');
                if (@stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new MailFailed('The encrypted connection could not be set up (certificate?).');
                }
                $this->expect($stream, "EHLO $name", 250, 'EHLO');
            }
            if ($s->user !== '') {
                $this->expect($stream, 'AUTH PLAIN ' . base64_encode("\0$s->user\0$s->password"), 235, 'the login');
            }
            $this->expect($stream, "MAIL FROM:<$s->from>", 250, 'the sender');
            $this->expect($stream, "RCPT TO:<$s->to>", 250, 'the recipient');
            $this->expect($stream, 'DATA', 354, 'DATA');
            $this->expect($stream, $this->message($subject, $text) . "\r\n.", 250, 'the message');
            fwrite($stream, "QUIT\r\n");
        } finally {
            fclose($stream);
        }
    }

    private function message(string $subject, string $text): string
    {
        $domain = substr((string) strrchr($this->settings->from, '@'), 1);
        $head = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            "From: <{$this->settings->from}>",
            "To: <{$this->settings->to}>",
            'Subject: ' . $subject,
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: quoted-printable',
            'Auto-Submitted: auto-generated',
        ];
        $body = quoted_printable_encode(str_replace("\n", "\r\n", $text));

        // a line that starts with a dot gets a second one, or it would end the message
        return implode("\r\n", $head) . "\r\n\r\n" . preg_replace('/^\./m', '..', $body);
    }

    /**
     * Sends a command (if any) and reads the answer. What was sent never goes into a message: it may hold the password.
     *
     * @param resource $stream
     */
    private function expect($stream, ?string $command, int $code, string $step): void
    {
        if ($command !== null && @fwrite($stream, "$command\r\n") === false) {
            throw new MailFailed("The connection broke at $step.");
        }
        do {
            $line = fgets($stream, 1024);
            if ($line === false) {
                throw new MailFailed("The mail server did not answer to $step.");
            }
        } while (($line[3] ?? '') === '-');
        if ((int) $line !== $code) {
            throw new MailFailed("The mail server refused $step: " . trim((string) preg_replace('/[^\x20-\x7E]/', ' ', $line)));
        }
    }
}
