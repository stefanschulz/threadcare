<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use ThreadCare\Activity\ActivityLog;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\Browser;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Remote\Transport;
use ThreadCare\Rules\Mode;
use ThreadCare\Rules\Planner;
use ThreadCare\Rules\Rules;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Rules\Verdict;
use ThreadCare\Security\Ledger;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Updating\Choice;
use ThreadCare\Updating\Hindrance;
use ThreadCare\Updating\Autopilot;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\ThreadSafe\ProfileChoice;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;

/** Updates by hand: choose, confirm, follow the run, tick off a failed one (docs/PHASE2.md 3.5). */
final class RunPages
{
    /** Seconds one step of a run may take: the update of a core on a slow host. */
    private const STEP = 300;

    /**
     * @param Closure(int): Transport $transport makes a transport with this timeout in seconds
     * @param Closure(MailSettings, int): Mailer $mailer
     */
    public readonly TimingStore $timing;

    public function __construct(
        private readonly SiteStore $store,
        public readonly RunStore $runs,
        private readonly string $data,
        private readonly Closure $transport,
        private readonly Closure $mailer,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
        $this->timing = new TimingStore($data);
    }

    /** The part of a site's page about updating: what can be chosen, or why nothing can. */
    public function section(Site $site): string
    {
        $reading = $this->store->reading($site->id);
        $inventory = $reading->inventory;
        $choice = Choice::of($site, $reading, $this->runs->blocking($site->id));
        $id = Html::e($site->id);
        switch ($choice->hindrance) {
            case Hindrance::Blocked:
                $text = $choice->blocking?->state === Run::RUNNING ? 'An update of this site is running.' : 'An update failed and waits for you.';

                return self::tile('Update', '<p class="notice warning">' . $text . ' <a href="' . ($choice->blocking === null ? '' : self::link($site, $choice->blocking)) . '">Show it</a></p>');
            case Hindrance::Nothing:
                return '';
            case Hindrance::OldConnector:
                return self::tile('Update', '<p>The connector of this site is too old to update. Install its newest version.</p>');
            case Hindrance::NoBackup:
                return self::tile('Update', '<p>No backup source is chosen for this site. <a href="?page=site&amp;id=' . $id . '">Choose one on the site’s page</a>, in the box <em>Updates</em>.</p>');
            default:
                break;
        }
        $rows = '';
        foreach ($choice->options as $n => $option) {
            $rows .= '<li><label class="check"><input type="checkbox" name="c' . $n . '" value="' . Html::e($option->key()) . '"' . ($option->allowed ? '' : ' disabled') . '> '
                . ($inventory === null ? '' : self::component($inventory, $option->component)) . '</label>' . ($option->allowed ? '' : '<small>' . Html::e($option->why) . '</small>') . '</li>';
        }

        return self::tile('Update', '<form method="post" action="?page=confirm&amp;id=' . $id . '">' . Html::token($this->csrf)
            . '<ul class="choose">' . $rows . '</ul>' . ($choice->free() === 0
                ? '<p>The site allows none of these. Its administrator sets this in the connector.</p>'
                : '<button>Update selected</button>') . '</form>');
    }

    public function history(Site $site): string
    {
        $rows = '';
        foreach (array_slice($this->runs->of($site->id), 0, 20) as $run) {
            $done = count(array_filter($run->items, static fn (Item $i): bool => $i->state === Item::DONE));
            $rows .= '<li><a href="' . self::link($site, $run) . '">' . Html::time($run->created) . '</a>' . ($run->byRules ? ' automatically' : ($run->together ? ' started together' : '')) . ': ' . Html::e($run->state)
                . ($run->state === Run::FAILED && $run->ticked !== null ? ', ticked off' : '') . ", $done of " . count($run->items) . ' updated</li>';
        }

        return $rows === '' ? '' : self::tile('History', "<ul>$rows</ul>");
    }

    /** @param array<string, mixed> $session */
    public function handle(string $page, Site $site, array &$session): ?Response
    {
        $post = $this->request->isPost();
        $back = Response::redirect('?page=updates&id=' . $site->id);
        if ($page === 'rules' && $post) {
            $this->saveExceptions($site);
            $session['flash'] = Notice::ok('Saved.')->toSession();

            return $back;
        }
        if ($page === 'confirm' && $post) {
            return $this->confirm($site);
        }
        if ($page === 'start' && $post) {
            try {
                $run = $this->runner()->create($site, $this->chosen(), time(), address: $this->request->remoteAddress, confirmed: true);
            } catch (RuntimeException $e) {
                $session['flash'] = Notice::error($e->getMessage())->toSession();

                return $back;
            }

            return Response::redirect(self::url($site, $run->id));
        }
        if (!in_array($page, ['run', 'step', 'tick', 'stop'], true)) {
            return null;
        }
        $run = $this->runs->find($site->id, $this->request->query('run') ?? '');
        if ($run === null) {
            return Html::page('Not found', '<p>There is no such update.</p>', $this->csrf, 404, true);
        }
        if ($page === 'step' && $post) {
            return Response::redirect(self::url($site, $run->id))->then(fn () => $this->step($site, $run->id));
        }
        if ($page === 'stop' && $post) {
            $this->runner()->stop($site, $run->id, address: $this->request->remoteAddress);

            return Response::redirect(self::url($site, $run->id));
        }
        if ($page === 'tick' && $post) {
            if ($this->request->post('sure') === '1') {
                $this->runner()->tick($site, $run->id, time(), address: $this->request->remoteAddress);
            }

            return Response::redirect(self::url($site, $run->id));
        }

        return $this->run($site, $run);
    }

    private function confirm(Site $site): Response
    {
        $inventory = $this->store->reading($site->id)->inventory;
        $chosen = $this->chosen();
        $rows = '';
        $hidden = '';
        foreach ($inventory->components ?? [] as $c) {
            if ($inventory !== null && $c->offered !== null && in_array("$c->kind $c->id", $chosen, true)) {
                $rows .= '<li>' . self::component($inventory, $c) . '</li>';
                $hidden .= '<input type="hidden" name="c' . substr_count($hidden, '<input') . '" value="' . Html::e(Planner::version($c->kind, $c->id, $c->offered)) . '">';
            }
        }
        $id = Html::e($site->id);
        if ($rows === '') {
            return Html::page('Update', '<p>Nothing is selected.</p><p><a href="?page=updates&amp;id=' . $id . '">Back</a></p>', $this->csrf, 400, true);
        }

        return Html::page('Update ' . $site->name, '<p>These are updated, one after the other:</p><ul class="choose">' . $rows . '</ul>'
            . $this->backupStatement($site)
            . $this->presenceStatement([$site])[$site->id]
            . '<form method="post" action="?page=start&amp;id=' . $id . '">' . Html::token($this->csrf) . $hidden
            . '<button data-busy="Starting…">Update now</button></form><p><a href="?page=updates&amp;id=' . $id . '">Do not update</a></p>', $this->csrf, 200, true);
    }

    /**
     * For a page of confirmation: whether somebody is at work. A warning, the update can be started anyway.
     *
     * @param list<Site> $sites
     * @return array<string, string> by site id
     */
    public function presenceStatement(array $sites): array
    {
        $answers = (new PresenceView($this->store, $this->transport))->ask($sites);

        return array_map(static fn ($answer): string => Html::notice(PresenceView::text($answer), PresenceView::kind($answer)), $answers);
    }

    private function step(Site $site, string $id): void
    {
        ignore_user_abort(true);
        @set_time_limit(self::STEP + 60);
        $run = $this->runner()->advance($site, $id, time());
        if ($run !== null) {
            (new FailureMail($this->data, $this->runs, $this->mailer))->send($site, $run, 20);
        }
    }

    private function run(Site $site, Run $run): Response
    {
        $rows = '';
        foreach ($run->items as $item) {
            $messages = '';
            foreach ($item->messages as $message) {
                $messages .= '<small>' . Html::e($message) . '</small>';
            }
            $badge = [Item::DONE => 'ok', Item::FAILED => 'problem', Item::RUNNING => 'update', Item::SKIPPED => 'warning'][$item->state] ?? '';
            $rows .= '<li><span>' . Html::e($item->name) . ' <span class="ver">' . Html::e("$item->from → $item->to") . '</span></span>'
                . '<span class="badge ' . $badge . '">' . Html::e($item->state) . '</span>' . $messages . '</li>';
        }
        $messages = '';
        foreach ($run->messages as $message) {
            $messages .= Html::notice($message, 'warning');
        }
        $id = Html::e($site->id);
        $action = '?page=%s&amp;id=' . $id . '&amp;run=' . Html::e($run->id);
        // the backup is made first, so it stands first: below the updates it read as their result
        $body = $messages . ($run->backup === '' ? '' : '<p>Before the updates: ' . Html::e($run->backup) . '</p>') . '<ul class="steps">' . $rows . '</ul>';
        $busy = $run->state === Run::RUNNING && $this->runs->busy($site->id);
        if ($run->state === Run::RUNNING) {
            // the same page whether a step is going or not: what renews itself must not move the Stop button
            $doing = ['check' => 'checks the site', 'read' => 'reads the site', 'backup' => 'sees to the backup', 'update' => 'updates', 'close' => 'reads the site again'];
            $body .= '<p>ThreadCare ' . ($doing[$run->step] ?? 'works') . '. Leave this page open, or come back: the cron address goes on with it.</p>';
            // app.css hides this form where the script takes the steps by itself
            if (!$busy) {
                $body .= '<form method="post" data-auto="' . ($run->waitsForBackup() || $run->unanswered() ? 5000 : 1500) . '" action="' . sprintf($action, 'step') . '">' . Html::token($this->csrf) . '<button data-busy="Updating…">Continue</button></form>';
            }
        } elseif ($run->state === Run::FAILED && $run->ticked === null) {
            $body .= '<p class="notice">The update failed. This site is not updated again until you tick it off. Look at the site first: often it is '
                . 'enough to switch off the one plugin or extension.</p>'
                . '<form method="post" action="' . sprintf($action, 'tick') . '">' . Html::token($this->csrf)
                . '<label class="check"><input type="checkbox" name="sure" value="1"> I have seen to it</label><button>Tick off</button></form>';
        }
        if ($run->state === Run::RUNNING) {
            $body .= $this->runs->stopRequested($site->id, $run->id)
                ? '<p class="notice warning">Stopping: nothing further is started. What is being updated is finished first.</p>'
                : '<form method="post" action="' . sprintf($action, 'stop') . '">' . Html::token($this->csrf) . '<button class="danger">Stop</button></form>';
        }
        $body .= '<p><a href="?page=site&amp;id=' . $id . '">Back to the site</a></p>';
        $state = [Run::RUNNING => 'running', Run::DONE => 'done', Run::FAILED => 'failed', Run::REFUSED => 'not started'][$run->state] ?? $run->state;

        return Html::page("Update $state: $site->name", $body, $this->csrf, 200, true, refresh: $busy ? 5 : 0);
    }

    public function runner(): Runner
    {
        $slow = ($this->transport)(self::STEP);
        $pages = ($this->transport)(30);

        return new Runner(
            $this->store,
            $this->runs,
            $slow,
            new SiteCheck($pages instanceof Browser ? $pages : new StreamTransport(30)),
            new Backups($this->data, $slow instanceof ApiTransport ? $slow : new StreamTransport(self::STEP)),
            $this->activity(),
        );
    }

    public function activity(): ActivityLog
    {
        return new ActivityLog($this->data . '/activity.log');
    }

    /**
     * The choice of the backup source: the field, and below it what the chosen profile backs up. A site without a choice
     * has the one profile preselected that looks like it; it is taken only when the person saves.
     *
     * @return array{string, string}
     */
    private function sourceField(Site $site): array
    {
        $choices = ProfileChoice::for($site, (new ConnectionStore($this->data))->all(), $this->store->all());
        $suggested = array_values(array_filter($choices, static fn (ProfileChoice $c): bool => $c->suggested));
        $preset = $site->backup === '' && count($suggested) === 1;
        $selected = $preset ? $suggested[0]->setting : $site->backup;
        $option = static fn (string $value, string $text, string $about = ''): string => '<option value="' . Html::e($value) . '"'
            . ($about === '' ? '' : ' data-about="' . Html::e($about) . '"') . ($value === $selected ? ' selected' : '') . '>' . Html::e($text) . '</option>';

        $options = $option('', 'Not chosen: ThreadCare does not update this site') . $option(NoBackup::NAME, 'Update without a backup');
        $groups = [];
        $shown = '';
        foreach ($choices as $c) {
            $group = $c->suggested ? 'Suggested for this site' : ($c->usedBy === [] ? 'Profiles of ThreadSafe' : 'Used by another site');
            $groups[$group] = ($groups[$group] ?? '') . $option($c->setting, $c->label . ($c->usedBy === [] ? '' : ' – used by ' . implode(', ', $c->usedBy)), $c->about);
            $shown = $c->setting === $selected ? $c->about : $shown;
        }
        foreach ($groups as $group => $inside) {
            $options .= '<optgroup label="' . $group . '">' . $inside . '</optgroup>';
        }
        if ($selected !== '' && $selected !== NoBackup::NAME && $shown === '') {
            $options .= $option($selected, 'Gone: choose anew');
        }

        return [
            '<label>Source<select name="backup" data-about="#backup-about">' . $options . '</select></label>',
            '<p class="hint" id="backup-about">' . Html::e($shown) . '</p>'
                . ($preset ? '<p><small>Suggested by the address or name of the site; <em>Save</em> takes it.</small></p>' : ''),
        ];
    }

    /** The tile of what happens around an update: the backup before it and the check after it, each with its overlay. */
    public function settings(Site $site): string
    {
        $action = '?page=edit&id=' . $site->id;
        $found = $this->profile($site->backup);
        $backup = match (true) {
            $site->backup === '' => 'not chosen',
            $site->backup === NoBackup::NAME => 'none',
            $found !== null => "ThreadSafe: {$found[1]['name']}",
            default => 'gone, choose anew',
        };
        [$source, $about] = $this->sourceField($site);
        $rules = $this->store->rules($site->id);
        $timing = $this->timing->load();
        $row = static fn (string $label, string $value, string $pen): string => '<div><dt>' . $label . '</dt><dd>' . Html::e($value) . ' ' . $pen . '</dd></div>';

        return '<section class="tile"><header><h2>Updates</h2></header><dl class="rows facts-rows">'
            . $row('Backup before', $backup, Html::pen('backup', 'Choose the backup'))
            . $row('Check after', $site->checkText === '' ? 'front page and login page' : "both pages, and \"$site->checkText\"", Html::pen('check', 'Set the check'))
            . $row('Automatic updates', self::byItself($rules), Html::pen('rules', 'Set the automatic updates'))
            . $row('Window', ($rules->window === null ? 'as set for all sites: ' : '') . WindowForm::describe($timing->windowFor($rules)) . " ($timing->zone)", Html::pen('window', 'Set the window'))
            . '</dl></section>'
            . Html::editor('rules', 'Automatic updates', $action, '<label class="check"><input type="checkbox" name="on" value="1"' . ($rules->on ? ' checked' : '') . '> Update this site by itself</label>'
                . '<label class="check"><input type="checkbox" name="minor" value="1"' . ($rules->minor ? ' checked' : '') . '> Also minor updates, not only patches</label>'
                . '<label>Days a version waits<input type="number" name="wait" min="0" max="' . Rules::MOST_WAIT_DAYS . '" value="' . $rules->waitDays . '" required></label>'
                . '<label class="check"><input type="checkbox" name="security" value="1"' . ($rules->securityNow ? ' checked' : '') . '> Updates that end a known vulnerability do not wait</label>'
                . '<p><small>Major updates wait for you. Switch off other automatic updates of this site (WordPress itself, EasyUpdates, HTProtect).</small></p>', $this->csrf)
            . Html::editor('window', 'Window of this site', $action, '<label class="check"><input type="checkbox" name="own" value="1"' . ($rules->window !== null ? ' checked' : '') . '> A window of its own</label>'
                . WindowForm::fields($timing->windowFor($rules))
                . '<p><small>Otherwise the one under <a href="?page=system&amp;part=automatic">System &gt; Automatic</a> holds.</small></p>', $this->csrf)
            . Html::editor('backup', 'Backup before an update', $action, $source . $about
                . '<p><small>Without a backup you restore a broken site from your own. For ThreadSafe, pair it first under '
                . '<a href="?page=system&amp;part=backup">System &gt; Backup</a>.</small></p>', $this->csrf)
            . Html::editor('check', 'Check after an update', $action, '<p>The front page and the login page must answer as before the update, without a PHP error.</p>'
                . '<label>Text that is always on the front page (optional)<input name="check" maxlength="200" value="' . Html::e($site->checkText) . '"></label>'
                . '<p><small>If it is missing after an update, the update has failed.</small></p>', $this->csrf);
    }

    /**
     * The overlays "rules" and "window" of {@see settings()}.
     */
    public function saveRules(Site $site, string $part): Notice
    {
        $old = $this->store->rules($site->id);
        if ($part === 'window') {
            $window = null;
            if ($this->request->post('own') === '1') {
                $window = WindowForm::read($this->request);
                if ($window === null) {
                    return Notice::error('Not saved: a window needs a day and both times.');
                }
            }
            $this->store->saveRules($site->id, new Rules($old->on, $old->minor, $old->waitDays, $old->components, $window, $old->securityNow));

            return Notice::ok('Saved.');
        }
        $wait = (string) $this->request->post('wait');
        if (preg_match('/^\d{1,3}$/D', $wait) !== 1 || (int) $wait > Rules::MOST_WAIT_DAYS) {
            return Notice::error('Not saved: the days to wait are a number up to ' . Rules::MOST_WAIT_DAYS . '.');
        }
        $on = $this->request->post('on') === '1';
        $this->store->saveRules($site->id, new Rules($on, $this->request->post('minor') === '1', (int) $wait, $old->components, $old->window, $this->request->post('security') === '1'));

        return $on && ($site->backup === '' || $site->backup === NoBackup::NAME)
            ? Notice::warning('Saved. Nothing is updated by itself until a backup source is chosen.')
            : Notice::ok('Saved.');
    }

    /** What the rules will do with the pending updates, and the exceptions for single components. */
    public function rulesTile(Site $site, int $now): string
    {
        $reading = $this->store->reading($site->id);
        $inventory = $reading->inventory;
        if ($inventory === null) {
            return '';
        }
        $rules = $this->store->rules($site->id);
        $timing = $this->timing->load();
        $window = $timing->windowFor($rules);
        $hold = Planner::hold($site, $rules, $reading, $this->runs->blocking($site->id) !== null, $now);
        // not before the day after the last run by the rules
        $free = $now;
        foreach ($this->runs->of($site->id) as $run) {
            $free = $run->byRules ? max($free, $run->created + Autopilot::PAUSE) : $free;
        }
        $when = static function (int $from) use ($window, $timing): string {
            $next = $window->next($from, $timing->zone());

            return $next === null ? 'never: the window has no day' : (new DateTimeImmutable("@$next"))->setTimezone($timing->zone())->format('Y-m-d H:i');
        };
        $rows = '';
        $shown = [];
        $n = 0;
        foreach (Planner::plan($inventory, $rules, $this->store->seen($site->id), $this->store->refused($site->id), $now, $site, (new Ledger($this->data, $this->store, Vulnerabilities::sources($this->data)))->fixes($site->id)) as $planned) {
            $c = $planned->component;
            $key = "$c->kind $c->id";
            $says = match ($planned->verdict) {
                Verdict::Take => $hold ?? 'taken from ' . $when($free),
                Verdict::Young => $hold ?? 'waits, taken from ' . $when(max($free, $planned->from ?? $now)),
                Verdict::Off => 'by hand: automatic updates are off',
                Verdict::Never => 'never',
                Verdict::ByHand => 'by hand',
                Verdict::Major => 'by hand: major',
                Verdict::Minor => 'by hand: minor',
                Verdict::Unknown => 'by hand: the version cannot be told apart',
                Verdict::Site => 'by hand: the site does not allow it',
                Verdict::Refused => 'by hand: its package could not be downloaded',
                Verdict::Unobtainable => 'by hand: no package offered',
                Verdict::Exposed => 'not over http: pair the site with its https address',
            };
            // two offers of one component have one exception
            $rows .= '<li>' . self::component($inventory, $c) . ' <small>' . Html::e($says) . '</small>'
                . (isset($shown[$key]) ? '' : self::exception($n++, $key, $rules)) . '</li>';
            $shown[$key] = true;
        }
        foreach (array_diff_key($rules->components, $shown) as $key => $mode) {
            $rows .= '<li>' . Html::e($key) . ' <small>nothing pending</small>' . self::exception($n++, $key, $rules) . '</li>';
        }

        return $rows === '' ? '' : self::tile('Per component', '<p>What the automatic updates do with each pending update, and the exceptions. Times in ' . Html::e($timing->zone) . '.</p><form method="post" action="?page=rules&amp;id=' . Html::e($site->id) . '">'
            . Html::token($this->csrf) . '<ul class="choose rules">' . $rows . '</ul><button>Save the exceptions</button></form>');
    }

    private static function exception(int $n, string $key, Rules $rules): string
    {
        $current = isset($rules->components[$key]) ? $rules->components[$key]->value : '';
        $options = '';
        foreach (['' => 'by its kind', 'automatic' => 'automatic', 'hand' => 'by hand', 'never' => 'never'] as $value => $text) {
            $options .= '<option value="' . $value . '"' . ($value === $current ? ' selected' : '') . ">$text</option>";
        }

        return '<input type="hidden" name="k' . $n . '" value="' . Html::e($key) . '"><select name="m' . $n . '" aria-label="Rule for ' . Html::e($key) . '">' . $options . '</select>';
    }

    private function saveExceptions(Site $site): void
    {
        $old = $this->store->rules($site->id);
        $components = $old->components;
        for ($n = 0; ($key = $this->request->post("k$n")) !== null; $n++) {
            $mode = Mode::tryFrom((string) $this->request->post("m$n"));
            if ($mode === null) {
                unset($components[$key]);
            } else {
                $components[$key] = $mode;
            }
        }
        $this->store->saveRules($site->id, new Rules($old->on, $old->minor, $old->waitDays, $components, $old->window, $old->securityNow));
    }

    private static function byItself(Rules $rules): string
    {
        return $rules->on
            ? ($rules->minor ? 'patch and minor updates' : 'patches only') . ", after $rules->waitDays days"
            : 'off';
    }

    /** What was posted by {@see settings()}, or nothing if there is no such source. */
    public function backupSetting(string $posted): string
    {
        return $posted === NoBackup::NAME || $this->profile($posted) !== null ? $posted : '';
    }

    /** A sentence if the chosen profile seems to back up another site, else nothing. */
    public function backupWarning(Site $site): string
    {
        $profile = $this->profile($site->backup)[1] ?? null;
        // only a web address has a host to compare: a local profile names a path, which may begin like one ("//server/...")
        $theirs = $profile === null || preg_match('#^https?://#i', $profile['site']) !== 1 ? '' : (string) parse_url($profile['site'], PHP_URL_HOST);
        $ours = (string) parse_url($site->url, PHP_URL_HOST);
        $same = static fn (string $host): string => (string) preg_replace('/^www\./', '', strtolower($host));

        return $theirs === '' || $same($theirs) === $same($ours) ? ''
            : " Warning: the chosen profile backs up $theirs, this site is $ours. Is it the right one?";
    }

    public function backupStatement(Site $site): string
    {
        if ($site->backup === NoBackup::NAME) {
            return '<p class="notice warning">There is <strong>no backup</strong>: this site is set to be updated without one. '
                . 'If an update breaks the site, you restore it yourself.</p>';
        }
        $found = $this->profile($site->backup);
        if ($found === null) {
            return Html::notice('The backup source of this site is gone; nothing will be updated.', 'warning');
        }

        return '<p>First ThreadSafe backs up the profile <strong>' . Html::e($found[1]['name']) . '</strong> (' . Html::e($found[1]['site']) . '); '
            . 'a backup younger than an hour serves. Without a backup nothing is updated.</p>' . Html::notice(trim($this->backupWarning($site)), 'warning');
    }

    /** @return array{string, array{id: string, name: string, site: string}}|null connection id and profile */
    private function profile(string $setting): ?array
    {
        if (!str_starts_with($setting, ThreadSafeBackups::PREFIX)) {
            return null;
        }
        [$id, $profile] = explode('/', substr($setting, strlen(ThreadSafeBackups::PREFIX)), 2) + [1 => ''];
        $found = (new ConnectionStore($this->data))->find($id)?->profile($profile);

        return $found === null ? null : [$id, $found];
    }

    /** @return list<string> */
    private function chosen(): array
    {
        // a field each: the request holds texts only
        $chosen = [];
        foreach ($this->request->post as $name => $value) {
            if (preg_match('/^c\d+$/D', (string) $name) === 1) {
                $chosen[] = $value;
            }
        }

        return $chosen;
    }

    public static function component(Inventory $inventory, Component $c): string
    {
        $kind = Classifier::classify($inventory->system, $c)->value;

        return '<span>' . Html::e($c->name) . ' <span class="ver">' . Html::e(ltrim("$c->installed → $c->offered")) . '</span> '
            . '<span class="badge k-' . $kind . '">' . $kind . '</span>'
            . ($c->obtainable ? '' : '<small class="note warning">No package is offered: check the licence or download key on the site. The update will probably fail.</small>') . '</span>';
    }

    private static function tile(string $title, string $body): string
    {
        return '<section class="tile wide"><header><h2>' . $title . '</h2></header>' . $body . '</section>';
    }

    private static function url(Site $site, string $run): string
    {
        return "?page=run&id=$site->id&run=$run";
    }

    private static function link(Site $site, Run $run): string
    {
        return Html::e(self::url($site, $run->id));
    }
}
