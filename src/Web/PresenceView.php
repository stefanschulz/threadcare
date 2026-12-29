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
        $ago = self::ago($answer);
        $seen = $ago === null ? '' : ", last seen $ago";

        return ($answer->active === 1 ? '1 person is at work' : "$answer->active people are at work") . "$seen.";
    }

    private static function ago(Presence $answer): ?string
    {
        if ($answer->active === 0 || $answer->last === null) {
            return null;
        }
        $minutes = intdiv(max(0, time() - $answer->last), 60);

        return $minutes === 0 ? 'just now' : "$minutes min ago";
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

    private const SYSTEMS = ['all' => 'All', 'joomla' => 'Joomla', 'wordpress' => 'WordPress'];

    /**
     * The page of all sites. "Check now" asks the sites that are ticked; with none ticked, all that the filter shows. The
     * filter needs no script, as on the overview, and is sent with the form, so that it bounds what is asked.
     */
    public function page(Request $request, string $csrf): string
    {
        $sites = $this->store->all();
        if ($sites === []) {
            return '<p>There are no sites yet.</p>';
        }
        $asked = $request->isPost();
        $show = (string) $request->post('show');
        $show = isset(self::SYSTEMS[$show]) ? $show : 'all';
        $system = $count = [];
        foreach ($sites as $site) {
            $system[$site->id] = $this->store->reading($site->id)->inventory->system ?? '';
        }
        foreach (array_keys(self::SYSTEMS) as $key) {
            $count[$key] = $key === 'all' ? count($sites) : count(array_keys($system, $key, true));
        }
        $shown = array_values(array_filter($sites, static fn (Site $s): bool => $show === 'all' || $system[$s->id] === $show));
        $ticked = array_values(array_filter($shown, static fn (Site $s): bool => $request->post("s_$s->id") === '1'));
        $chosen = $ticked === [] ? $shown : $ticked;
        $answers = $asked ? $this->ask($chosen) : [];

        $busy = $unknown = 0;
        $rows = '';
        foreach ($sites as $site) {
            $answer = $answers[$site->id] ?? null;
            $state = '<span class="badge">not asked</span>';
            $people = $seen = '–';
            if ($answer !== null) {
                $word = !$answer instanceof Presence ? 'unknown' : ($answer->active === 0 ? 'free' : 'at work');
                $busy += $word === 'at work' ? 1 : 0;
                $unknown += $word === 'unknown' ? 1 : 0;
                $state = '<span class="badge ' . self::kind($answer) . '">' . $word . '</span>';
                if ($answer instanceof Presence) {
                    $people = (string) $answer->active;
                    $seen = self::ago($answer) ?? $seen;
                } else {
                    $state .= '<small>' . Html::e($answer) . '</small>';
                }
            }
            $rows .= '<tr class="' . Html::e($system[$site->id]) . '"><td><input type="checkbox" name="s_' . Html::e($site->id) . '" value="1" aria-label="Select '
                . Html::e($site->name) . '"' . ($request->post("s_$site->id") === '1' ? ' checked' : '') . '></td>'
                . '<th scope="row"><a href="?page=site&amp;id=' . Html::e($site->id) . '">' . Html::e($site->name) . '</a></th>'
                . '<td>' . $state . '</td><td>' . $people . '</td><td>' . Html::e($seen) . '</td></tr>';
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
            // "all sites" only when really all of them were asked
            $free = match (true) {
                $chosen === [] => 'There was no site to ask.',
                count($chosen) === count($sites) => 'All sites are free.',
                $ticked !== [] => count($ticked) === 1 ? 'The selected site is free.' : 'The ' . count($ticked) . ' selected sites are free.',
                default => 'All ' . self::SYSTEMS[$show] . ' sites are free.',
            };
            $said = Html::notice($parts === [] ? $free : implode(' ', $parts), $parts === [] && $chosen !== [] ? 'ok' : 'warning');
        }

        $radios = '';
        $filter = '<div class="filter"><span class="filter-label">Show</span>';
        foreach (self::SYSTEMS as $key => $label) {
            // the radio buttons stand before the bar and the table, so that the stylesheet can reach both from them
            $radios .= '<input class="f" type="radio" name="show" value="' . $key . '" id="p-' . $key . '"' . ($key === $show ? ' checked' : '') . '>';
            $filter .= '<label for="p-' . $key . '">' . $label . ' <b>' . $count[$key] . '</b></label>';
        }

        return $said . '<p>Editors and administrators seen within the last 15 minutes. Who types for longer without the editor saving can be missed.</p>'
            . '<form method="post" action="?page=presence">' . Html::token($csrf) . $radios . $filter . '</div>'
            . '<div class="scroll"><table class="presence"><thead><tr><th></th><th>Site</th><th>State</th><th>At work</th><th>Last seen</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>'
            . '<div class="bulk"><button data-busy="Asking the sites…">Check now</button><span>With none ticked, all sites shown are asked.</span></div></form>';
    }
}
