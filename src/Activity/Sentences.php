<?php

declare(strict_types=1);

namespace ThreadCare\Activity;

/**
 * An entry in words (docs/PHASE6.md 3.4), made from the event and its values and not stored, so that an entry of an older release still reads
 * after the wording changes. The site is not in the sentence: the page shows it in a column of its own. The result is plain text; the page
 * escapes it.
 */
final class Sentences
{
    public static function of(Entry $entry): string
    {
        $v = $entry->values;

        return match ($entry->event) {
            'run.start' => 'Update run started' . match ($v['by'] ?? '') {
                'rules' => ' by the rules',
                'together' => ' together with other sites',
                'cli' => ' from the command line',
                default => '',
            } . self::count($v['items'] ?? null, 'update'),
            'run.held' => 'Update run held back: somebody is at work',
            'run.done' => 'Update run finished' . self::count($v['items'] ?? null, 'update'),
            'run.failed' => 'Update run failed' . self::why($v),
            'run.refused' => 'Update run refused' . self::why($v),
            'run.ticked' => 'Failed update run ticked off',
            'run.stop' => 'Update run asked to stop',
            'backup.done' => 'Backup before the update made',
            'backup.failed' => 'Backup before the update failed' . self::why($v),
            'read.manual' => 'Site read by hand',
            'read.all' => 'All sites read by hand' . self::count($v['sites'] ?? null, 'site'),
            'read.failed' => 'Site stopped answering' . self::why($v),
            'read.recovered' => 'Site answers again',
            'site.add' => 'Site added',
            'site.rename' => 'Site renamed' . (isset($v['from']) ? ' from ' . self::value($v['from']) : ''),
            'site.pair' => 'Site paired again',
            'site.remove' => 'Site removed',
            'site.update-choice' => 'Backup before updates set' . (isset($v['choice']) ? ' to ' . self::value($v['choice']) : ''),
            'site.rules' => 'Rules of automatic updates changed',
            'mail.settings' => 'Mail settings changed',
            'mail.test' => 'Test mail sent',
            'mail.failed' => 'Mail could not be sent' . self::why($v),
            'system.timezone' => 'Time zone set' . (isset($v['zone']) ? ' to ' . self::value($v['zone']) : ''),
            'system.backup-connection' => 'Connection to the backup source changed',
            'system.cron-renew' => 'Cron address renewed',
            'login' => 'Logged in' . (isset($v['via']) ? ' with ' . self::value($v['via']) : ''),
            'logout' => 'Logged out',
            'login.failed' => 'Login refused' . self::why($v),
            'passkey.failed' => 'Login with a passkey refused' . self::why($v),
            'passkey.add' => 'Passkey added' . self::device($v),
            'passkey.rename' => 'Passkey renamed' . self::device($v),
            'passkey.remove' => 'Passkey removed' . self::device($v),
            'password.change' => 'Password changed',
            'two-factor.on' => 'Second factor set up',
            'two-factor.off' => 'Second factor switched off',
            'self-update.staged' => 'ThreadCare ' . self::version($v) . 'unpacked, not yet running',
            'self-update.switch' => 'ThreadCare switched to ' . self::version($v, ''),
            'self-update.rollback' => 'ThreadCare went back to ' . self::version($v, ''),
            'self-update.failed' => 'Update of ThreadCare failed' . self::why($v),
            'activity.limited' => 'More than the allowed number of ' . self::value($v['of'] ?? 'events') . ' within an hour; the rest is counted, not written',
            'vulnerabilities.read' => 'Vulnerabilities read in full from ' . ($v['source'] ?? 'a source') . ': ' . ($v['entries'] ?? 0) . ' entries, ' . ($v['removed'] ?? 0) . ' removed',
            'vulnerabilities.failed' => 'No answer for a day about vulnerabilities from ' . ($v['source'] ?? 'a source'),
            'system.sources' => 'Sources of vulnerabilities set: ' . ($v['sources'] ?? 'none'),
            default => $entry->event,
        };
    }

    /** @param array<string, bool|int|float|string> $v */
    private static function why(array $v): string
    {
        return isset($v['reason']) && $v['reason'] !== '' ? ': ' . self::value($v['reason']) : '';
    }

    /** @param array<string, bool|int|float|string> $v */
    private static function device(array $v): string
    {
        return isset($v['device']) && $v['device'] !== '' ? ': ' . self::value($v['device']) : '';
    }

    /** @param array<string, bool|int|float|string> $v */
    private static function version(array $v, string $suffix = ' '): string
    {
        return isset($v['version']) ? self::value($v['version']) . $suffix : '';
    }

    private static function count(bool|int|float|string|null $count, string $noun): string
    {
        return is_int($count) && $count > 0 ? ' (' . $count . ' ' . $noun . ($count === 1 ? '' : 's') . ')' : '';
    }

    private static function value(bool|int|float|string $value): string
    {
        return is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
    }
}
