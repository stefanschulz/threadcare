<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use DateTimeImmutable;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Verdict;
use ThreadCare\Rules\Window;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

/**
 * The plan of all sites at once (docs/PHASE3B.md): for each site whether the rules are on, its window, when the rules
 * will start a run next and what the last one did; the rules and the window of several sites are set together.
 */
final class SchedulePage
{
    private const SORTS = ['name' => 'Site', 'next' => 'Next start', 'rules' => 'Automatic'];

    public function __construct(
        private readonly SiteStore $store,
        private readonly RunStore $runs,
        private readonly TimingStore $timing,
        private readonly Cron $cron,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
    }

    public function render(int $now, string $flash): string
    {
        $sort = (string) $this->request->query('sort');
        $sort = isset(self::SORTS[$sort]) ? $sort : 'next';
        $desc = $this->request->query('dir') === 'desc';
        $rows = $this->rows($now);
        usort($rows, static function (array $a, array $b) use ($sort, $desc): int {
            $byName = strcasecmp($a['site']->name, $b['site']->name);
            // sites that start nothing come last in either direction
            if ($sort === 'next' && ($a['next'] === null || $b['next'] === null)) {
                return $a['next'] === $b['next'] ? $byName : ($a['next'] === null ? 1 : -1);
            }
            $order = match ($sort) {
                'name' => $byName,
                'next' => $a['next'] <=> $b['next'],
                default => (int) $b['rules']->on <=> (int) $a['rules']->on,
            };

            return ($desc ? -$order : $order) ?: $byName;
        });

        $zone = $this->timing->load();
        $default = $zone->window;
        $link = static function (string $key) use ($sort, $desc): string {
            $next = $key === $sort && !$desc ? 'desc' : 'asc';

            return '<th><a href="?page=schedule&amp;sort=' . $key . '&amp;dir=' . $next . '"' . ($key === $sort ? ' aria-current="true"' : '') . '>' . self::SORTS[$key]
                . ($key === $sort ? ($desc ? ' ▾' : ' ▴') : '') . '</a></th>';
        };
        $head = '<th></th>' . $link('rules') . $link('name') . $link('next') . '<th>Window</th><th>Pending</th><th>Last automatic run</th>';

        $body = '';
        $editors = '';
        foreach ($rows as $row) {
            $site = $row['site'];
            $rules = $row['rules'];
            $editors .= $this->editor($site, $row['window'], $rules->window !== null);
            $body .= '<tr><td><input type="checkbox" name="s_' . Html::e($site->id) . '" value="1" aria-label="Select ' . Html::e($site->name) . '"></td>'
                . '<td>' . self::power($site, $rules) . '</td>'
                . '<th scope="row"><a href="?page=site&amp;id=' . Html::e($site->id) . '">' . Html::e($site->name) . '</a></th>'
                . '<td>' . $row['nextText'] . ($rules->on ? '<small><a href="?page=site&amp;id=' . Html::e($site->id) . '" title="Change what ' . Html::e($site->name) . ' takes by itself">' . ($rules->minor ? 'patches and minor' : 'patches only') . ', wait ' . $rules->waitDays . ' d</a></small>' : '') . '</td>'
                . '<td>' . Html::e(WindowForm::describe($row['window'])) . ' ' . Html::pen('w-' . $site->id, 'Set the window of ' . $site->name)
                . ($rules->window === null ? ' <small>(default)</small>' : ' <small>(own)</small>') . '</td>'
                . '<td>' . $row['pending'] . ($row['taken'] > 0 ? ' <small>' . $row['taken'] . ' by itself</small>' : '') . '</td>'
                . '<td>' . $row['last'] . '</td></tr>';
        }
        $table = $rows === []
            ? '<p>No site is paired yet.</p>'
            : '<div class="scroll"><table class="schedule"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>'
                . '<div class="bulk"><span>For the selected sites:</span>'
                . '<button name="do" value="on">Automatic on</button><button name="do" value="off">Automatic off</button>'
                . '<button name="do" value="default">Use the default window</button>'
                . '<button type="button" popovertarget="edit-window-all">Set one window</button></div>'
                // inside the form, so that the ticks of the table go with it
                . '<div popover id="edit-window-all" class="editor"><h2>One window for the selected sites</h2>' . WindowForm::fields($default)
                . '<div class="row"><button name="do" value="window">Set the window</button>'
                . '<button type="button" class="link" popovertarget="edit-window-all" popovertargetaction="hide">Cancel</button></div></div>';

        return AutomaticPage::cronHint($this->store, $this->timing, $this->cron)
            . ($flash === '' ? '' : Html::notice($flash, 'ok'))
            . '<p>ThreadCare updates the sites with automatic updates on by itself, each in its window.</p>'
            . '<p>Times in ' . Html::e($zone->zone) . ', as set under <a href="?page=system&amp;part=automatic">System &gt; Automatic</a>. A schedule is a promise: the cron address must be called while a window is open.</p>'
            . '<form method="post" action="?page=schedule">' . Html::token($this->csrf)
            // Enter in a field must not press the first switch of the table
            . '<button hidden name="do" value="none" tabindex="-1" aria-hidden="true"></button>' . $table . '</form>' . $editors;
    }

    /** Sets the rules or the window of the sites that were ticked; says what it did. */
    public function apply(): string
    {
        $toggle = (string) $this->request->post('toggle');
        if ($toggle !== '') {
            return $this->toggle($toggle);
        }
        $do = (string) $this->request->post('do');
        $window = null;
        if ($do === 'window') {
            $window = WindowForm::read($this->request);
            if ($window === null) {
                return 'Not saved: a window needs a day and both times.';
            }
        } elseif (!in_array($do, ['on', 'off', 'default'], true)) {
            return 'Nothing was done.';
        }
        $count = 0;
        $unbacked = 0;
        foreach ($this->store->all() as $site) {
            if ($this->request->post("s_$site->id") !== '1') {
                continue;
            }
            $old = $this->store->rules($site->id);
            $this->store->saveRules($site->id, match ($do) {
                'on' => new Rules(true, $old->minor, $old->waitDays, $old->components, $old->window),
                'off' => new Rules(false, $old->minor, $old->waitDays, $old->components, $old->window),
                default => new Rules($old->on, $old->minor, $old->waitDays, $old->components, $window),
            });
            $count++;
            $unbacked += $do === 'on' && ($site->backup === '' || $site->backup === 'none') ? 1 : 0;
        }
        if ($count === 0) {
            return 'Tick the sites first.';
        }

        return ($count === 1 ? 'Saved for 1 site.' : "Saved for $count sites.")
            . ($unbacked > 0 ? " $unbacked of them have no backup source and are not updated by themselves until one is chosen." : '');
    }

    /** Turns the rules of one site on if they are off, and off if they are on. */
    private function toggle(string $id): string
    {
        $site = $this->store->find($id);
        if ($site === null) {
            return 'Nothing was done.';
        }
        $old = $this->store->rules($id);
        $this->store->saveRules($id, new Rules(!$old->on, $old->minor, $old->waitDays, $old->components, $old->window));

        return 'Automatic updates of ' . $site->name . ($old->on ? ' are off.' : ' are on.')
            . (!$old->on && ($site->backup === '' || $site->backup === 'none') ? ' Nothing is updated by itself until a backup source is chosen.' : '');
    }

    /** @return list<array{site: Site, rules: Rules, window: Window, next: int|null, nextText: string, pending: int, taken: int, last: string}> */
    private function rows(int $now): array
    {
        $timing = $this->timing->load();
        $rows = [];
        foreach ($this->store->all() as $site) {
            $rules = $this->store->rules($site->id);
            $reading = $this->store->reading($site->id);
            $window = $timing->windowFor($rules);
            $runs = $this->runs->of($site->id);
            $hold = Planner::hold($site, $rules, $reading, $this->runs->blocking($site->id) !== null, $now);
            // not before the day after the last run by the rules
            $free = $now;
            $last = null;
            foreach ($runs as $run) {
                if ($run->byRules) {
                    $free = max($free, $run->created + Autopilot::PAUSE);
                    $last ??= $run;
                }
            }
            $pending = 0;
            $ready = 0;
            $taken = 0;
            $from = PHP_INT_MAX;
            foreach ($reading->inventory === null ? [] : Planner::plan($reading->inventory, $rules, $this->store->seen($site->id), $this->store->refused($site->id), $now, $site) as $planned) {
                $pending++;
                if ($planned->verdict === Verdict::Take) {
                    $ready++;
                    $taken++;
                } elseif ($planned->verdict === Verdict::Young) {
                    $taken++;
                    $from = min($from, $planned->from ?? $now);
                }
            }
            // what is ready goes at the next window; if everything still waits, at the first window after the wait
            $next = $hold === null && $taken > 0 ? $window->next($ready > 0 ? $free : max($free, $from), $timing->zone()) : null;
            $text = match (true) {
                $next !== null => (new DateTimeImmutable("@$next"))->setTimezone($timing->zone())->format('Y-m-d H:i'),
                $hold !== null => '<small>' . Html::e($hold) . '</small>',
                $taken > 0 => '<small>The window has no day.</small>',
                default => '<small>Nothing to take.</small>',
            };
            $rows[] = ['site' => $site, 'rules' => $rules, 'window' => $window, 'next' => $next, 'nextText' => $text, 'pending' => $pending, 'taken' => $taken, 'last' => self::lastText($last)];
        }

        return $rows;
    }

    /** The window of one site, in an overlay of its own (the form of the table cannot hold another one). */
    private function editor(Site $site, Window $window, bool $own): string
    {
        $id = 'edit-w-' . Html::e($site->id);

        return '<div popover id="' . $id . '" class="editor"><h2>Window of ' . Html::e($site->name) . '</h2><form method="post" action="?page=schedule">'
            . Html::token($this->csrf) . '<input type="hidden" name="s_' . Html::e($site->id) . '" value="1">' . WindowForm::fields($window)
            . '<div class="row"><button name="do" value="window">Save</button>' . ($own ? '<button name="do" value="default" class="link">Use the default window</button>' : '')
            . '<button type="button" class="link" popovertarget="' . $id . '" popovertargetaction="hide">Cancel</button></div></form></div>';
    }

    /** The switch of the rules of one site: a button that turns them on or off. */
    private static function power(Site $site, Rules $rules): string
    {
        $label = ($rules->on ? 'Automatic updates are on. Switch them off for ' : 'Automatic updates are off. Switch them on for ') . $site->name;

        return '<button class="power' . ($rules->on ? ' on' : '') . '" name="toggle" value="' . Html::e($site->id) . '" title="' . Html::e($label) . '" aria-label="' . Html::e($label) . '" aria-pressed="' . ($rules->on ? 'true' : 'false') . '">'
            . '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 3.5v8M6.6 7a8 8 0 1 0 10.8 0"/></svg></button>';
    }

    private static function lastText(?Run $run): string
    {
        if ($run === null) {
            return '<small>none</small>';
        }

        return Html::e($run->state) . ' <small>' . Html::time($run->created) . '</small>';
    }
}
