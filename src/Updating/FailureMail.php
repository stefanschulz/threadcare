<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use Closure;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Site\Site;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;

/** The mail about a failed update, or one that could not start for want of a backup (docs/CONCEPT.md 7). */
final class FailureMail
{
    /** @param Closure(MailSettings, int): Mailer $mailer */
    public function __construct(private readonly string $data, private readonly RunStore $runs, private readonly Closure $mailer)
    {
    }

    /** Sends it if it is due; a mail that cannot go stays due. Without mail settings nothing is sent. */
    public function send(Site $site, Run $run, int $timeout): bool
    {
        $settings = MailSettings::load($this->data);
        if ($run->mail !== 'due' || $settings === null) {
            return false;
        }
        [$subject, $text] = self::compose($site, $run);
        try {
            ($this->mailer)($settings, $timeout)->send($subject, $text);
        } catch (MailFailed) {
            return false;
        }
        // sending takes its time, and the run may have been ticked off meanwhile: only the mail is noted in what is there now
        $this->runs->inTurn($run->site, function () use ($run): void {
            $now = $this->runs->find($run->site, $run->id);
            if ($now !== null) {
                $now->mail = 'sent';
                $this->runs->save($now);
            }
        });
        $run->mail = 'sent';

        return true;
    }

    /** @return array{string, string} */
    public static function compose(Site $site, Run $run): array
    {
        $lines = ["Site: $site->name", ''];
        foreach ($run->items as $item) {
            $lines[] = "$item->name ($item->kind): $item->from -> $item->to: $item->state";
            foreach ($item->state === Item::FAILED ? $item->messages : [] as $message) {
                $lines[] = "    $message";
            }
        }
        array_push($lines, '', ...$run->messages);
        array_push($lines, '', $run->backup);
        if ($run->state === Run::FAILED) {
            array_push(
                $lines,
                '',
                'No further update of this site is made until you tick this run off.',
                'To restore: often it is enough to switch off the one plugin or extension. If the update changed the',
                'database, only restoring the whole backup helps.'
                . (str_starts_with($run->source, ThreadSafeBackups::PREFIX)
                    ? ' ThreadSafe restores into an empty directory and an empty database only: empty both first (its docs/RESTORE.md).'
                    : '')
            );
        }
        $subject = $run->state === Run::FAILED ? 'ThreadCare: an update failed' : 'ThreadCare: nothing updated, no backup';

        return [$subject, preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', ' ', implode("\n", $lines)) . "\n"];
    }
}
