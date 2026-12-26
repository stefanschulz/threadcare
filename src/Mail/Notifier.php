<?php

declare(strict_types=1);

namespace ThreadCare\Mail;

use Closure;
use ThreadCare\Security\Ledger;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Pending;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

/**
 * What is mailed: the summary, daily or weekly, also when there is nothing to report, and one mail when a site stops
 * answering. "Stops" means that a second attempt failed too, so that a single hiccup says nothing. The summary also says
 * what was updated since the previous one, by hand or by the rules.
 */
final class Notifier
{
    private const EVERY = ['daily' => 86400, 'weekly' => 7 * 86400];

    /** @param Closure(MailSettings, int): Mailer $mailer makes a mailer with this timeout in seconds */
    public function __construct(
        private readonly string $data,
        private readonly SiteStore $store,
        private readonly Closure $mailer,
        private readonly ?RunStore $runs = null,
        private readonly ?Ledger $ledger = null,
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

            if ($this->vulnerabilities($mailer)) {
                $result = 'sent';
            }

            $every = self::EVERY[$settings->summary];
            if ($complete && $now - $state['summaryDue'] >= $every) {
                $mailer->send(...$this->summary($now));
                $state['summaryAt'] = $now;
                // counted on from the time it was due, not from this call: else a call a second early puts the mail off
                // to the next one, and it wanders through the day. After a long pause it starts anew from here.
                $next = $state['summaryDue'] + $every;
                $state['summaryDue'] = $now - $next >= $every ? $now : $next;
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

    /**
     * One mail, at once, for what concerns a site for the first time and for what an update is now offered for.
     *
     * @throws MailFailed
     */
    private function vulnerabilities(Mailer $mailer): bool
    {
        // while a source is first read, every call would find more: the first mail tells all of it
        if ($this->ledger === null || !$this->ledger->complete()) {
            return false;
        }
        $new = $lines = [];
        foreach ($this->ledger->records() as $record) {
            if ($record['gone'] !== null || $record['hidden'] || (($record['told'] ?? false) && (!$record['fixed'] || ($record['toldFix'] ?? false)))) {
                continue;
            }
            $new[] = $record;
            $state = match (true) {
                $record['fixed'] => "update to {$record['offered']} ends it",
                $record['offered'] !== null => "the offered {$record['offered']} does not end it",
                default => 'no update offered',
            };
            $score = $record['score'] === null ? 'not rated' : 'score ' . number_format($record['score'], 1);
            $lines[] = self::clean($this->store->find($record['site'])->name ?? $record['site']) . ': ' . self::clean($record['name']) . ' ' . self::clean($record['installed'])
                . ", {$record['finding']}, $score" . ($record['sure'] ? '' : ', unsure') . "\n    $state\n    " . self::clean($record['links'][0]['url'] ?? '') . ' (' . self::clean($record['links'][0]['source'] ?? '') . ')';
        }
        if ($new === []) {
            return false;
        }
        $count = count($new);
        $mailer->send('ThreadCare: ' . ($count === 1 ? '1 known vulnerability' : "$count known vulnerabilities") . ' to look at', implode("\n\n", $lines) . "\n");
        $this->ledger->told($new);

        return true;
    }

    /**
     * @param int|null $since what was installed after this time is told; by default since the last summary
     * @return array{string, string} subject and text
     */
    public function summary(int $now, ?int $since = null): array
    {
        if ($since === null) {
            $last = $this->state()['summaryAt'];
            $every = self::EVERY[MailSettings::load($this->data)->summary ?? 'daily'] ?? self::EVERY['daily'];
            $since = $last > 0 ? $last : $now - $every;
        }
        $lines = [];
        // a run that ended while this call worked belongs to this mail: the next one counts from now on
        $this->runs?->forget();
        $known = $this->ledger?->counts() ?? [];
        // counted from what was read last, where no source is chosen any more
        $frozen = $this->ledger?->frozenAt();
        $asOf = $frozen ? ' (as of ' . gmdate('Y-m-d', $frozen) . ')' : '';
        $updates = 0;
        $unread = 0;
        $installed = 0;
        foreach ($this->store->all() as $site) {
            $reading = $this->store->reading($site->id);
            $done = $this->done($site, $since);
            $installed += $done['count'];
            $vulnerable = $known[$site->id] ?? 0;
            $lines[] = $this->line($site, $reading, $now) . ($vulnerable === 0 ? '' : ', ' . ($vulnerable === 1 ? '1 known vulnerability' : "$vulnerable known vulnerabilities") . $asOf) . $done['text'];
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
        if ($installed > 0) {
            $subject .= ', ' . ($installed === 1 ? '1 update' : "$installed updates") . ' installed';
        }

        return ["ThreadCare: $subject", $total === 0 ? "No site is paired.\n" : implode("\n", $lines)];
    }

    /** What went wrong at the last attempt to send; empty if nothing did. */
    public function lastError(): string
    {
        return $this->state()['error'];
    }

    /**
     * The updates installed on a site since a time, from the runs that ended after it.
     *
     * @return array{count: int, text: string}
     */
    private function done(Site $site, int $since): array
    {
        $count = 0;
        $text = '';
        foreach ($this->runs?->of($site->id) ?? [] as $run) {
            if ($run->finished === null || $run->finished <= $since) {
                continue;
            }
            $by = $run->byRules ? 'automatically' : 'by hand';
            $when = gmdate('Y-m-d H:i', $run->finished) . ' UTC';
            foreach ($run->items as $item) {
                if ($item->state === Item::DONE) {
                    $count++;
                    $name = $item->name !== '' ? $item->name : $item->id;
                    $text .= '    installed ' . self::clean("$item->kind $name $item->from -> $item->to") . " ($by, $when)\n";
                }
            }
            if ($run->state === Run::FAILED) {
                $text .= "    " . ($run->byRules ? 'an automatic run' : 'a run by hand') . " failed and blocks the site, $when\n";
            }
        }

        return ['count' => $count, 'text' => $text];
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

    /**
     * summaryAt is when the last summary went, summaryDue the point of its rhythm that it stood for.
     *
     * @return array{summaryAt: int, summaryDue: int, error: string, failing: array<string, array{since: int, told: bool}>}
     */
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

        $at = is_array($data) && is_int($data['summaryAt'] ?? null) ? $data['summaryAt'] : 0;

        return [
            'summaryAt' => $at,
            'summaryDue' => is_array($data) && is_int($data['summaryDue'] ?? null) ? $data['summaryDue'] : $at,
            'error' => is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : '',
            'failing' => $failing,
        ];
    }
}
