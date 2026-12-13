<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

interface Mailer
{
    /**
     * Sends plain text to the recipient of the settings. The subject is plain ASCII.
     *
     * @throws MailFailed
     */
    public function send(string $subject, string $text): void;
}
