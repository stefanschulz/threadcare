<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use ThreadCare\Protocol\Presence;
use ThreadCare\Remote\PresenceAsker;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

/**
 * Who is at work on the sites, asked while somebody waits for the page: nothing of it is kept. A site that was not asked
 * or cannot say is "unknown", never free.
 */
final class PresenceView
{
    /** @param Closure(int): Transport $transport makes a transport with this timeout in seconds */
    public function __construct(private readonly SiteStore $store, private readonly Closure $transport) {}

    /**
     * @param list<Site> $sites
     * @return array<string, Presence|string> by site id; a string says why a site is unknown
     */
    public function ask(array $sites): array
    {
        // those that could not be read last time come last: they would take the time of the others
        usort($sites, fn (Site $a, Site $b): int => ($this->store->reading($a->id)->failure !== null) <=> ($this->store->reading($b->id)->failure !== null));
        $limit = (int) ini_get('max_execution_time');
        $end = microtime(true) + min($limit > 0 ? $limit : 30, 50) - 3;
        $answers = [];
        foreach ($sites as $site) {
            $left = (int) ($end - microtime(true));
            if ($left < 2) {
                $answers[$site->id] = 'Not asked: the time of this request was up.';
                continue;
            }
            try {
                $answers[$site->id] = (new PresenceAsker($this->store, ($this->transport)(min($left, PresenceAsker::TIMEOUT))))->ask($site);
            } catch (ReadFailed $e) {
                $answers[$site->id] = $e->getMessage();
            }
        }

        return $answers;
    }

    public static function text(Presence|string $answer): string
    {
        if (!$answer instanceof Presence) {
            return "Unknown whether somebody is at work: $answer";
        }
        if ($answer->active === 0) {
            return 'Nobody is at work.';
        }
        $minutes = $answer->last === null ? null : intdiv(max(0, time() - $answer->last), 60);
        $seen = $minutes === null ? '' : ', last seen ' . ($minutes === 0 ? 'just now' : "$minutes min ago");

        return ($answer->active === 1 ? '1 person is at work' : "$answer->active people are at work") . "$seen.";
    }

    /** "ok" only for a site that says that nobody is there. */
    public static function kind(Presence|string $answer): string
    {
        return $answer instanceof Presence && $answer->active === 0 ? 'ok' : 'warning';
    }

    public static function notice(Presence|string $answer): Notice
    {
        return self::kind($answer) === 'ok' ? Notice::ok(self::text($answer)) : Notice::warning(self::text($answer));
    }

    /** The page of all sites. $asked is null until "Check now" was pressed. */
    public function page(bool $asked, string $csrf): string
    {
        $sites = $this->store->all();
        if ($sites === []) {
            return '<p>There are no sites yet.</p>';
        }
        $answers = $asked ? $this->ask($sites) : [];
        $busy = $unknown = 0;
        $rows = '';
        foreach ($sites as $site) {
            $answer = $answers[$site->id] ?? null;
            $badge = '';
            if ($answer !== null) {
                $state = !$answer instanceof Presence ? 'unknown' : ($answer->active === 0 ? 'free' : 'at work');
                $busy += $state === 'at work' ? 1 : 0;
                $unknown += $state === 'unknown' ? 1 : 0;
                $badge = '<span class="badge ' . self::kind($answer) . '">' . $state . '</span><small>' . Html::e(self::text($answer)) . '</small>';
            }
            $rows .= '<li><span><a href="?page=site&amp;id=' . Html::e($site->id) . '">' . Html::e($site->name) . '</a></span>' . $badge . '</li>';
        }
        $said = '';
        if ($asked) {
            $parts = [];
            if ($busy > 0) {
                $parts[] = 'Somebody is at work on ' . $busy . ($busy === 1 ? ' site.' : ' sites.');
            }
            if ($unknown > 0) {
                $parts[] = $unknown . ($unknown === 1 ? ' site cannot say.' : ' sites cannot say.');
            }
            $said = Html::notice($parts === [] ? 'All sites are free.' : implode(' ', $parts), $parts === [] ? 'ok' : 'warning');
        }

        return $said . '<p>Editors and administrators seen within the last 15 minutes. Who types for longer without the editor saving can be missed.</p>'
            . '<form method="post" action="?page=presence">' . Html::token($csrf) . '<button data-busy="Asking the sites…">Check now</button></form>'
            . '<ul class="steps">' . $rows . '</ul>';
    }
}
