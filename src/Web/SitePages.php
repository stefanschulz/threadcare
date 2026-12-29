<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use InvalidArgumentException;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Release\Home;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Schedule\Round;
use ThreadCare\Security\Ledger;
use ThreadCare\Security\Vulnerabilities;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\PhpReleases;

/** The overview, the page of a site, adding, removing and reading one. For a logged-in administrator only (see {@see App}). */
final class SitePages
{
    /** @param Closure(int): Transport $transport */
    public function __construct(
        private readonly SiteStore $store,
        private readonly Cron $cron,
        private readonly PhpReleases $releases,
        private readonly Closure $transport,
        private readonly Request $request,
        private readonly string $csrf,
        private readonly RunPages $updates,
        private readonly ?ActivityPage $activityPage = null,
        private readonly ?string $newer = null,
        private readonly ?string $data = null,
    ) {
    }

    /** @param array<string, mixed> $session holds a message from one page to the next */
    public function handle(string $page, array &$session): Response
    {
        $post = $this->request->isPost();
        $flash = Notice::fromSession($session['flash'] ?? null)->html();
        unset($session['flash']);

        if ($page === '') {
            $overview = new Overview($this->store, $this->releases, $this->csrf, $this->updates->runs, $this->updates->timing, $this->newer, $this->ledger()?->counts() ?? [], $this->ledger());

            return $this->page('Sites', $overview->render(time(), $this->cron->lastCall(), $flash) . ($this->vulnerabilityPage()?->block() ?? '') . ($this->activityPage?->block() ?? ''), action: $overview->actions());
        }
        if ($page === 'vulnerabilities') {
            $security = $this->vulnerabilityPage();
            if ($security !== null) {
                if ($post) {
                    $session['flash'] = $security->apply()->toSession();

                    return Response::redirect('?page=vulnerabilities');
                }

                return $this->page('Vulnerabilities', $security->render(time(), $flash), nav: 'vulnerabilities');
            }
        }
        if ($page === 'presence' && $this->request->query('id') === null) {
            return $this->page('Presence', $flash . (new PresenceView($this->store, $this->transport))->page($this->request, $this->csrf), nav: 'presence');
        }
        if ($page === 'readall' && $post) {
            $session['flash'] = $this->readAll()->toSession();

            return Response::redirect('./');
        }
        if ($page === 'system') {
            // the part "mail" is MailPage's

            return $this->cronPage();
        }
        if ($page === 'stopall' && $post) {
            $session['flash'] = (new UpdatesPage($this->store, $this->updates->runs, $this->updates, $this->request, $this->csrf))->stopAll()->toSession();

            return Response::redirect('?page=pending&follow=1');
        }
        if ($page === 'startall' && $post) {
            $session['flash'] = (new UpdatesPage($this->store, $this->updates->runs, $this->updates, $this->request, $this->csrf))->start()->toSession();

            return Response::redirect('?page=pending&follow=1');
        }
        if ($page === 'pending' || $page === 'review') {
            $all = new UpdatesPage($this->store, $this->updates->runs, $this->updates, $this->request, $this->csrf);
            if ($page === 'review') {
                if (!$post) {
                    return Response::redirect('?page=pending');
                }
                [$body, $status] = $all->review();

                return $this->page('Update', $body, $status, 'pending');
            }

            // right after a start the page follows the runs; it is not renewed otherwise, so that no choice is lost
            return $this->page('Updates', $all->render($flash), nav: 'pending', refresh: $this->request->query('follow') === '1' && $all->running() ? 8 : 0);
        }
        if ($page === 'schedule') {
            $schedule = new SchedulePage($this->store, $this->updates->runs, $this->updates->timing, $this->cron, $this->request, $this->csrf, $this->ledger());
            if ($post) {
                $session['flash'] = $schedule->apply()->toSession();

                return Response::redirect('?page=schedule');
            }

            return $this->page('Schedule', $schedule->render(time(), $flash), nav: 'schedule');
        }
        if ($page === 'add') {
            return $post ? $this->add($session) : $this->addForm('', '', 200);
        }
        $site = $this->store->find($this->request->query('id') ?? '');
        if ($site === null) {
            return $this->page('Not found', '<p>There is no such page or site.</p>', 404);
        }
        $response = $this->updates->handle($page, $site, $session);
        if ($response !== null) {
            return $response;
        }
        if ($page === 'updates') {
            return $this->updatesPage($site, $flash);
        }
        if ($page === 'site') {
            return $this->site($site, $flash);
        }
        if ($page === 'edit' && $post) {
            return $this->edit($site, $session);
        }
        if ($page === 'presence' && $post) {
            $answer = (new PresenceView($this->store, $this->transport))->ask([$site])[$site->id];
            $session['flash'] = PresenceView::notice($answer)->toSession();

            return Response::redirect('?page=site&id=' . $site->id);
        }
        if ($page === 'check' && $post) {
            $session['flash'] = $this->check($site)->toSession();
            $this->note('read.manual', $site);

            return Response::redirect('?page=site&id=' . $site->id);
        }
        if ($page === 'remove' && $post) {
            if ($this->request->post('sure') !== '1') {
                $session['flash'] = Notice::warning('Tick the box to remove the site.')->toSession();

                return Response::redirect('?page=site&id=' . $site->id);
            }
            $running = $this->updates->runs->running($site->id);
            if ($running !== null) {
                return $this->page('Remove', '<p class="notice warning" role="alert">An update of this site is running, so it cannot be removed now. '
                    . '<a href="?page=run&amp;id=' . Html::e($site->id) . '&amp;run=' . Html::e($running->id) . '">Follow it, or stop it there</a>.</p>', 409);
            }
            $this->store->remove($site->id);
            $this->note('site.remove', $site);
            $session['flash'] = Notice::ok("Removed \"$site->name\". Switch pairing off on the site too.")->toSession();

            return Response::redirect('./');
        }

        return $this->page('Not found', '<p>There is no such page.</p>', 404);
    }

    /** The findings, matched again if a site was read since. */
    private function ledger(): ?Ledger
    {
        if ($this->data === null) {
            return null;
        }
        $ledger = new Ledger($this->data, $this->store, Vulnerabilities::sources($this->data));
        $ledger->update(time());

        return $ledger;
    }

    private function vulnerabilityPage(): ?VulnerabilityPage
    {
        $ledger = $this->ledger();

        return $ledger === null ? null : new VulnerabilityPage((string) $this->data, $ledger, Vulnerabilities::sources((string) $this->data), $this->store, $this->request, $this->csrf);
    }

    /** A line with a button that copies it (app.js does the copying). */
    private static function copyable(string $id, string $text): string
    {
        return '<p class="copyline"><code id="' . $id . '">' . Html::e($text) . '</code><button type="button" class="js-only" data-copy="#' . $id . '">Copy</button></p>';
    }

    private function cronPage(): Response
    {
        $base = substr($this->request->path, 0, (int) strrpos($this->request->path, '/'));
        $base = str_ends_with($base, '/cron') ? '' : $base;
        $address = ($this->request->https ? 'https://' : 'http://') . $this->request->header('host') . $base . $this->cron->path();
        $last = $this->cron->lastCall();
        $command = '*/10 * * * * php ' . Home::command(dirname(__DIR__, 2)) . ' cron run >/dev/null';
        $body = Html::systemTabs('cron')
            . ($last === null ? '<p class="notice warning">The cron address has not been called yet.</p>' : '<p>Last call: ' . Html::time($last) . '</p>')
            . AutomaticPage::cronHint($this->store, $this->updates->timing, $this->cron)
            . '<p class="hint">The sites are read and the mails are sent only when something calls ThreadCare every few minutes: a cron job that '
            . 'fetches the address below, or one that runs the command. Either is enough.</p>'
            . '<h2>The address</h2>' . self::copyable('cron-address', $address)
            . self::copyable('cron-address-line', "*/10 * * * * curl -fsS '$address' >/dev/null")
            . '<p class="hint">Keep the address secret. It is in every access log of the web server that sees it.</p>'
            . '<h2>The command</h2>' . self::copyable('cron-command', $command)
            . '<p class="hint">The line for a crontab, if the host has one. Run it as the user of the web server, with PHP 8.4 or newer: give its full path if <code>php</code> is an older one there.</p>';

        return $this->page('System', $body, 200, 'system');
    }

    private function site(Site $site, string $flash, string $error = ''): Response
    {
        $overview = new Overview($this->store, $this->releases, $this->csrf, $this->updates->runs, $this->updates->timing, $this->newer);
        // the error of the last attempt stands in the tile
        $body = $flash . Html::notice($error) . $overview->detail($site, time(), $this->updates->settings($site))
            . Html::editor('name', 'Name of the site', '?page=edit&id=' . $site->id,
                '<label>Name<input name="name" required maxlength="100" value="' . Html::e($site->name) . '"></label>', $this->csrf);

        $there = '<form method="post" action="?page=presence&amp;id=' . Html::e($site->id) . '">' . Html::token($this->csrf)
            . '<button data-busy="Asking…" title="Is somebody at work on this site?">Who is there?</button></form>';

        return Html::page($site->name, $body, $this->csrf, $error === '' ? 200 : 400, true, '', Html::pen('name', 'Rename') . $there);
    }

    private function updatesPage(Site $site, string $flash): Response
    {
        $section = $this->updates->section($site);
        $body = $flash . ($section === '' ? '<p>Nothing to update.</p>' : $section) . $this->updates->rulesTile($site, time()) . $this->updates->history($site)
            . '<p><a href="?page=site&amp;id=' . Html::e($site->id) . '">Back to the site</a></p>';

        return $this->page("Updates: $site->name", $body, 200);
    }

    /**
     * One setting of a site, as its overlay sends it: "name", "pairing", "backup", "check", "rules" or "window". The id stays, and with it what
     * was read.
     *
     * @param array<string, mixed> $session
     */
    private function edit(Site $site, array &$session): Response
    {
        $part = $this->request->post('part');
        if ($part === 'rules' || $part === 'window') {
            $said = $this->updates->saveRules($site, $part);
            $session['flash'] = $said->toSession();
            if ($said->kind !== 'error') {
                $this->note('site.rules', $site, ['part' => $part]);
            }

            return Response::redirect('?page=site&id=' . $site->id);
        }
        $name = $site->name;
        $url = $site->url;
        $secret = $site->secret;
        $backup = $site->backup;
        $check = $site->checkText;
        $fingerprint = '';
        if ($part === 'name') {
            $name = trim((string) $this->request->post('name'));
            if ($name === '' || strlen($name) > 100) {
                return $this->site($site, '', 'Give the site a name of at most 100 characters.');
            }
        } elseif ($part === 'pairing') {
            try {
                ['url' => $url, 'secret' => $secret, 'fingerprint' => $fingerprint] = Pairing::decode((string) $this->request->post('pairing'));
            } catch (InvalidArgumentException $e) {
                return $this->site($site, '', $e->getMessage());
            }
        } elseif ($part === 'backup') {
            $backup = $this->updates->backupSetting((string) $this->request->post('backup'));
        } elseif ($part === 'check') {
            $check = mb_substr(trim((string) $this->request->post('check')), 0, 200);
        } else {
            return $this->site($site, '', 'Nothing to save.');
        }
        $changed = new Site($site->id, $name, $url, $secret, $backup, $check);
        $this->store->save($changed);
        match ($part) {
            'name' => $this->note('site.rename', $changed, ['from' => $site->name]),
            'pairing' => $this->note('site.pair', $changed),
            'backup' => $this->note('site.update-choice', $changed, ['choice' => $backup === '' ? 'nothing' : $backup]),
            default => null,
        };
        $warning = $part === 'backup' ? $this->updates->backupWarning($changed) : '';
        $said = $warning === '' ? Notice::ok('Saved.') : Notice::warning("Saved.$warning");
        if ($part === 'pairing') {
            $said = $this->paired("Paired again, fingerprint $fingerprint. ", $changed);
        }
        $session['flash'] = $said->toSession();

        return Response::redirect('?page=site&id=' . $site->id);
    }

    /** @param array<string, mixed> $session */
    private function add(array &$session): Response
    {
        $name = trim((string) $this->request->post('name'));
        if ($name === '' || strlen($name) > 100) {
            return $this->addForm($name, 'Give the site a name of at most 100 characters.', 400);
        }
        try {
            $pairing = Pairing::decode((string) $this->request->post('pairing'));
        } catch (InvalidArgumentException $e) {
            return $this->addForm($name, $e->getMessage(), 400);
        }
        $site = new Site($this->store->freeId($name), $name, $pairing['url'], $pairing['secret']);
        $this->store->save($site);
        $this->note('site.add', $site);
        $session['flash'] = $this->paired("Added, fingerprint {$pairing['fingerprint']}. ", $site)->toSession();

        return Response::redirect('?page=site&id=' . $site->id);
    }

    private function addForm(string $name, string $error, int $status): Response
    {
        return $this->page('Add a site', Html::notice($error)
            . '<p>Install the ThreadCare connector on the site, switch pairing on there and copy the pairing string.</p>'
            . '<form method="post" action="?page=add" class="card">' . Html::token($this->csrf)
            . '<label>Name<input name="name" required maxlength="100" value="' . Html::e($name) . '"></label>'
            . '<label>Pairing string<textarea name="pairing" rows="5" required autocomplete="off" spellcheck="false"></textarea></label>'
            . '<button data-busy="Reading…">Add and read</button></form>', $status);
    }

    /** @param array<string, bool|int|float|string> $more */
    private function note(string $event, Site $site, array $more = []): void
    {
        $this->updates->activity()->record($event, 'admin', $this->request->remoteAddress, ['site' => $site->id, 'name' => $site->name] + $more);
    }

    /** Reads a site that was just paired and says how that went. */
    private function paired(string $done, Site $site): Notice
    {
        $read = $this->check($site);
        $warning = str_starts_with($site->url, 'http://') ? ' Warning: plain HTTP, what the site answers can be read and forged on the way.' : '';
        $text = $done . $read->text . $warning;

        return match (true) {
            $read->kind !== 'ok' => Notice::error($text),
            $warning !== '' => Notice::warning($text),
            default => Notice::ok($text),
        };
    }

    private function check(Site $site): Notice
    {
        $limit = $this->limit();
        $reading = (new Checker($this->store, ($this->transport)(max(2, $limit - 1)), $this->updates->activity()))->check($site, time());

        return $reading->failure === null ? Notice::ok('The site was read.') : Notice::error('The site could not be read.');
    }

    private function readAll(): Notice
    {
        $round = (new Round($this->store, $this->transport, static fn (): float => microtime(true), $this->updates->activity()))->run($this->limit(), true);
        $this->updates->activity()->record('read.all', 'admin', $this->request->remoteAddress, ['sites' => $round['done']]);
        $read = 'Read ' . $round['done'] . ($round['done'] === 1 ? ' site.' : ' sites.');

        return $round['left'] === 0 ? Notice::ok($read) : Notice::warning("$read {$round['left']} left: press Read all again.");
    }

    /** Seconds a request may spend on reading sites. */
    private function limit(): int
    {
        return min($this->request->maxExecutionTime > 0 ? $this->request->maxExecutionTime : 30, 50);
    }

    private function page(string $title, string $body, int $status = 200, string $nav = '', string $action = '', int $refresh = 0): Response
    {
        return Html::page($title, $body, $this->csrf, $status, true, $nav, $action, $refresh);
    }
}
