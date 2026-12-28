<?php

declare(strict_types=1);

namespace ThreadCare\Updating;

use Closure;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailFailed;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/**
 * The sites whose automatic updates wait because somebody is at work (stage 9): in how many windows in a row, and whether
 * that was mailed. A site where somebody is always there would otherwise never be updated without anyone knowing.
 */
final class HeldBack
{
    /** Windows a site may be held back in before a mail says so. */
    public const WINDOWS = 3;

    /** @param Closure(MailSettings, int): Mailer $mailer */
    public function __construct(private readonly SiteStore $sites, private readonly string $data, private readonly Closure $mailer) {}

    /**
     * @param int $window when the window that is open now began
     * @return bool whether this is the first time in this window
     */
    public function note(Site $site, int $window): bool
    {
        $held = $this->sites->held($site->id);
        if ($held !== null && $held['window'] === $window) {
            return false;
        }
        $this->sites->saveHeld($site->id, ['window' => $window, 'count' => ($held['count'] ?? 0) + 1, 'mailed' => $held['mailed'] ?? false]);

        return true;
    }

    /** The site is no longer held back. */
    public function release(Site $site): void
    {
        $this->sites->saveHeld($site->id, null);
    }

    /** Sends the mail if it is due: once, after WINDOWS windows have passed. A mail that cannot go stays due. */
    public function mail(Site $site, int $timeout): bool
    {
        $held = $this->sites->held($site->id);
        $settings = MailSettings::load($this->data);
        if ($held === null || $held['mailed'] || $held['count'] <= self::WINDOWS || $settings === null) {
            return false;
        }
        try {
            ($this->mailer)($settings, $timeout)->send(
                'ThreadCare: updates wait, somebody is at work',
                "Site: $site->name\n\nAutomatic updates of this site have been held back in " . self::WINDOWS
                    . " windows in a row, because somebody was at work on it each time.\n\nThey go on waiting. "
                    . "Update the site by hand, or give it another window.\n"
            );
        } catch (MailFailed) {
            return false;
        }
        $this->sites->saveHeld($site->id, ['mailed' => true] + $held);

        return true;
    }
}
