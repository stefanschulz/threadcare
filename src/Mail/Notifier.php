<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

use Closure;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Pending;

/**
 * What is mailed: the summary, daily or weekly, also when there is nothing to report, and one mail when a site stops
 * answering. "Stops" means that a second attempt failed too, so that a single hiccup says nothing.
 */
final class Notifier
{
    private const EVERY = ['daily' => 86400, 'weekly' => 7 * 86400];

    /** @param Closure(MailSettings, int): Mailer $mailer makes a mailer with this timeout in seconds */
    public function __construct(
        private readonly string $data,
        private readonly SiteStore $store,
        private readonly Closure $mailer,
    ) {
    }

    public static function mailer(MailSettings $settings, int $timeout): Mailer
    {
        return $settings->transport === 'smtp' ? new SmtpMailer($settings, $timeout) : new PhpMailer($settings);
    }

    /**
     * Sends what is due. Nothing happens if mail is not set up.
     *
     * @param bool $complete whether every due site has been read: the summary waits for that
     * @return string|null "sent" or "failed", null if nothing was due
     */
    public function run(int $now, bool $complete, int $timeout): ?string
    {
        $settings = MailSettings::load($this->data);
        if ($settings === null) {
            return null;
        }
        $state = $this->state();
        $mailer = ($this->mailer)($settings, $timeout);
        $result = null;
        try {
            $alarm = [];
            $failing = [];
            foreach ($this->store->all() as $site) {
                $reading = $this->store->reading($site->id);
                if ($reading->failure === null || $reading->triedAt === null) {
                    continue;
                }
                $entry = $state['failing'][$site->id] ?? ['since' => $reading->triedAt, 'told' => false];
                if (!$entry['told'] && $reading->triedAt > $entry['since']) {
                    $alarm[] = $this->line($site, $reading, $now);
                    $entry['told'] = true;
                }
                $failing[$site->id] = $entry;
            }
            if ($alarm !== []) {
                $count = count($alarm);
                $mailer->send(
                    'ThreadCare: ' . ($count === 1 ? '1 site' : "$count sites") . ' stopped answering',
                    "Not read at two attempts in a row:\n\n" . implode("\n", $alarm)
                );
                $result = 'sent';
            }
            // noted only after the mail went out, so that a failed one is tried again
            $state['failing'] = $failing;

            if ($complete && $now - $state['summaryAt'] >= self::EVERY[$settings->summary]) {
                $mailer->send(...$this->summary($now));
                $state['summaryAt'] = $now;
                $result = 'sent';
            }
            $state['error'] = '';
        } catch (MailFailed $e) {
            $state['error'] = gmdate('Y-m-d H:i', $now) . ' UTC: ' . $e->getMessage();
            $result = 'failed';
        }
        file_put_contents("$this->data/mail-state.json", json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);

        return $result;
    }

    /** @return array{string, string} subject and text */
    public function summary(int $now): array
    {
        $lines = [];
        $updates = 0;
        $unread = 0;
        foreach ($this->store->all() as $site) {
            $reading = $this->store->reading($site->id);
            $lines[] = $this->line($site, $reading, $now);
            if ($reading->state($now) !== SiteState::Fresh) {
                $unread++;
            } elseif (Pending::summary($reading, $now) !== 'up to date') {
                $updates++;
            }
        }
        $total = count($lines);
        $subject = match (true) {
            $total === 0 => 'no site is paired',
            $updates === 0 && $unread === 0 => "all $total sites up to date",
            default => "$updates of $total sites with updates" . ($unread > 0 ? ", $unread not current" : ''),
        };

        return ["ThreadCare: $subject", $total === 0 ? "No site is paired.\n" : implode("\n", $lines)];
    }

    /** What went wrong at the last attempt to send; empty if nothing did. */
    public function lastError(): string
    {
        return $this->state()['error'];
    }

    private function line(Site $site, Reading $reading, int $now): string
    {
        $state = $reading->state($now);
        $text = self::clean($site->name) . ': ' . Pending::summary($reading, $now) . "\n";
        if ($state !== SiteState::Fresh) {
            $text .= "    $state->value" . ($reading->readAt === null ? '' : ', last read ' . gmdate('Y-m-d H:i', $reading->readAt) . ' UTC') . "\n";
            if ($reading->error !== '') {
                $text .= '    ' . self::clean($reading->error) . "\n";
            }
        }

        return $text;
    }

    private static function clean(string $text): string
    {
        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);
    }

    /** @return array{summaryAt: int, error: string, failing: array<string, array{since: int, told: bool}>} */
    private function state(): array
    {
        $file = "$this->data/mail-state.json";
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $failing = [];
        foreach (is_array($data) && is_array($data['failing'] ?? null) ? $data['failing'] : [] as $id => $entry) {
            if (is_array($entry) && is_int($entry['since'] ?? null) && is_bool($entry['told'] ?? null)) {
                $failing[(string) $id] = ['since' => $entry['since'], 'told' => $entry['told']];
            }
        }

        return [
            'summaryAt' => is_array($data) && is_int($data['summaryAt'] ?? null) ? $data['summaryAt'] : 0,
            'error' => is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : '',
            'failing' => $failing,
        ];
    }
}
