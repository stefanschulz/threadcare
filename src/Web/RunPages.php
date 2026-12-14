<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use RuntimeException;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Protocol\Allows;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\Browser;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Updating\Backups;
use ThreadCare\Updating\FailureMail;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\NoBackup;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\Runner;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\SiteCheck;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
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
    public function __construct(
        private readonly SiteStore $store,
        public readonly RunStore $runs,
        private readonly string $data,
        private readonly Closure $transport,
        private readonly Closure $mailer,
        private readonly Request $request,
        private readonly string $csrf,
    ) {
    }

    /** The part of a site's page about updating: what can be chosen, or why nothing can. */
    public function section(Site $site): string
    {
        $inventory = $this->store->reading($site->id)->inventory;
        $pending = $inventory === null ? [] : array_values(array_filter($inventory->components, static fn (Component $c): bool => $c->offered !== null));
        $blocking = $this->runs->blocking($site->id);
        if ($blocking !== null) {
            $text = $blocking->state === Run::RUNNING ? 'An update of this site is running.' : 'An update failed and waits for you.';

            return self::tile('Update', '<p class="notice warning">' . $text . ' <a href="' . self::link($site, $blocking) . '">Show it</a></p>');
        }
        if ($inventory === null || $pending === []) {
            return '';
        }
        if ($inventory->allows === null) {
            return self::tile('Update', '<p>The connector of this site is too old to update. Install its newest version.</p>');
        }
        if ($site->backup === '') {
            return self::tile('Update', '<p>No backup source is chosen for this site. <a href="?page=site&amp;id=' . Html::e($site->id) . '">Choose one on the site’s page</a>, in the box <em>Updates</em>.</p>');
        }
        $rows = '';
        $free = 0;
        foreach ($pending as $n => $c) {
            $kind = Classifier::classify($inventory->system, $c)->value;
            $allowed = Allows::permits($inventory->allows, $kind);
            $free += $allowed ? 1 : 0;
            $rows .= '<li><label class="check"><input type="checkbox" name="c' . $n . '" value="' . Html::e("$c->kind $c->id") . '"' . ($allowed ? '' : ' disabled') . '> '
                . self::component($inventory, $c) . '</label>' . ($allowed ? '' : '<small>The site does not allow this update.</small>') . '</li>';
        }

        return self::tile('Update', '<form method="post" action="?page=confirm&amp;id=' . Html::e($site->id) . '">' . Html::token($this->csrf)
            . '<ul class="choose">' . $rows . '</ul>' . ($free === 0
                ? '<p>The site allows none of these. Its administrator sets this in the connector.</p>'
                : '<button>Update selected</button>') . '</form>');
    }

    public function history(Site $site): string
    {
        $rows = '';
        foreach (array_slice($this->runs->of($site->id), 0, 20) as $run) {
            $done = count(array_filter($run->items, static fn (Item $i): bool => $i->state === Item::DONE));
            $rows .= '<li><a href="' . self::link($site, $run) . '">' . Html::time($run->created) . '</a>: ' . Html::e($run->state)
                . ($run->state === Run::FAILED && $run->ticked !== null ? ', ticked off' : '') . ", $done of " . count($run->items) . ' updated</li>';
        }

        return $rows === '' ? '' : self::tile('History', "<ul>$rows</ul>");
    }

    /** @param array<string, mixed> $session */
    public function handle(string $page, Site $site, array &$session): ?Response
    {
        $post = $this->request->isPost();
        $back = Response::redirect('?page=updates&id=' . $site->id);
        if ($page === 'confirm' && $post) {
            return $this->confirm($site);
        }
        if ($page === 'start' && $post) {
            try {
                $run = $this->runner()->create($site, $this->chosen(), time());
            } catch (RuntimeException $e) {
                $session['flash'] = $e->getMessage();

                return $back;
            }

            return Response::redirect(self::url($site, $run->id));
        }
        if (!in_array($page, ['run', 'step', 'tick'], true)) {
            return null;
        }
        $run = $this->runs->find($site->id, $this->request->query('run') ?? '');
        if ($run === null) {
            return Html::page('Not found', '<p>There is no such update.</p>', $this->csrf, 404, true);
        }
        if ($page === 'step' && $post) {
            $this->step($site, $run->id);

            return Response::redirect(self::url($site, $run->id));
        }
        if ($page === 'tick' && $post) {
            if ($this->request->post('sure') === '1') {
                $this->runner()->tick($site, $run->id, time());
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
                $hidden .= '<input type="hidden" name="c' . substr_count($hidden, '<input') . '" value="' . Html::e("$c->kind $c->id") . '">';
            }
        }
        $id = Html::e($site->id);
        if ($rows === '') {
            return Html::page('Update', '<p>Nothing is selected.</p><p><a href="?page=updates&amp;id=' . $id . '">Back</a></p>', $this->csrf, 400, true);
        }

        return Html::page('Update ' . $site->name, '<p>These are updated, one after the other:</p><ul class="choose">' . $rows . '</ul>'
            . $this->backupStatement($site)
            . '<form method="post" action="?page=start&amp;id=' . $id . '">' . Html::token($this->csrf) . $hidden
            . '<button data-busy="Starting…">Update now</button></form><p><a href="?page=updates&amp;id=' . $id . '">Do not update</a></p>', $this->csrf, 200, true);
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
        $body = $messages . '<ul class="steps">' . $rows . '</ul>' . ($run->backup === '' ? '' : '<p>' . Html::e($run->backup) . '</p>');
        if ($run->state === Run::RUNNING) {
            $doing = ['check' => 'checks the site', 'read' => 'reads the site', 'backup' => 'sees to the backup', 'update' => 'updates', 'close' => 'reads the site again'];
            $body .= '<p>ThreadCare ' . ($doing[$run->step] ?? 'works') . ' next. Leave this page open, or come back: the cron address goes on with it.</p>'
                . '<form method="post" data-auto="' . ($run->waitsForBackup() ? 5000 : 1500) . '" action="' . sprintf($action, 'step') . '">' . Html::token($this->csrf) . '<button data-busy="Updating…">Continue</button></form>';
        } elseif ($run->state === Run::FAILED && $run->ticked === null) {
            $body .= '<p class="notice">The update failed. This site is not updated again until you tick it off. Look at the site first: often it is '
                . 'enough to switch off the one plugin or extension.</p>'
                . '<form method="post" action="' . sprintf($action, 'tick') . '">' . Html::token($this->csrf)
                . '<label class="check"><input type="checkbox" name="sure" value="1"> I have seen to it</label><button>Tick off</button></form>';
        }
        $body .= '<p><a href="?page=site&amp;id=' . $id . '">Back to the site</a></p>';
        $state = [Run::RUNNING => 'running', Run::DONE => 'done', Run::FAILED => 'failed', Run::REFUSED => 'not started'][$run->state] ?? $run->state;

        return Html::page("Update $state: $site->name", $body, $this->csrf, 200, true);
    }

    private function runner(): Runner
    {
        $slow = ($this->transport)(self::STEP);
        $pages = ($this->transport)(30);

        return new Runner(
            $this->store,
            $this->runs,
            $slow,
            new SiteCheck($pages instanceof Browser ? $pages : new StreamTransport(30)),
            new Backups($this->data, $slow instanceof ApiTransport ? $slow : new StreamTransport(self::STEP)),
        );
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
        $choices = ['' => 'Not chosen: ThreadCare does not update this site', NoBackup::NAME => 'Update without a backup'];
        foreach ((new ConnectionStore($this->data))->all() as $connection) {
            foreach ($connection->profiles as $p) {
                $choices[ThreadSafeBackups::setting($connection->id, $p['id'])] = "ThreadSafe $connection->id: {$p['name']} ({$p['site']})";
            }
        }
        $options = '';
        foreach ($choices + [$site->backup => 'Gone: choose anew'] as $value => $text) {
            $options .= '<option value="' . Html::e($value) . '"' . ($value === $site->backup ? ' selected' : '') . '>' . Html::e($text) . '</option>';
        }
        $row = static fn (string $label, string $value, string $pen): string => '<div><dt>' . $label . '</dt><dd>' . Html::e($value) . ' ' . $pen . '</dd></div>';

        return '<section class="tile"><header><h2>Updates</h2></header><dl class="rows facts-rows">'
            . $row('Backup before', $backup, Html::pen('backup', 'Choose the backup'))
            . $row('Check after', $site->checkText === '' ? 'front page and login page' : "both pages, and \"$site->checkText\"", Html::pen('check', 'Set the check'))
            . '</dl></section>'
            . Html::editor('backup', 'Backup before an update', $action, '<label>Source<select name="backup">' . $options . '</select></label>'
                . '<p><small>Without a backup you restore a broken site from your own. For ThreadSafe, pair it first under '
                . '<a href="?page=system&amp;part=backup">System &gt; Backup</a>.</small></p>', $this->csrf)
            . Html::editor('check', 'Check after an update', $action, '<p>The front page and the login page must answer as before the update, without a PHP error.</p>'
                . '<label>Text that is always on the front page (optional)<input name="check" maxlength="200" value="' . Html::e($site->checkText) . '"></label>'
                . '<p><small>If it is missing after an update, the update has failed.</small></p>', $this->csrf);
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

    private function backupStatement(Site $site): string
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

    private static function component(Inventory $inventory, Component $c): string
    {
        $kind = Classifier::classify($inventory->system, $c)->value;

        return '<span>' . Html::e($c->name) . ' <span class="ver">' . Html::e(ltrim("$c->installed → $c->offered")) . '</span> '
            . '<span class="badge k-' . $kind . '">' . $kind . '</span></span>';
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
