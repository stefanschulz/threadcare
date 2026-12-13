<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

/** PHP's mail(): whatever the host has set up. It can only say that it took the message, not that it arrives. */
final class PhpMailer implements Mailer
{
    public function __construct(private readonly MailSettings $settings)
    {
    }

    public function send(string $subject, string $text): void
    {
        $headers = [
            'From' => $this->settings->from,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
            'Auto-Submitted' => 'auto-generated',
        ];
        if (!@mail($this->settings->to, $subject, quoted_printable_encode(str_replace("\n", "\r\n", $text)), $headers)) {
            throw new MailFailed('mail() did not take the message. This host may need SMTP.');
        }
    }
}
