<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use InvalidArgumentException;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\Transport;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\Classifier;
use ThreadCare\Update\Pending;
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
    ) {
    }

    /** @param array<string, mixed> $session holds a message from one page to the next */
    public function handle(string $page, array &$session): Response
    {
        $post = $this->request->isPost();
        $flash = is_string($session['flash'] ?? null) ? $session['flash'] : '';
        unset($session['flash']);

        if ($page === '') {
            $overview = new Overview($this->store, $this->releases, $this->csrf);

            return $this->page('Sites', $overview->render(time(), $this->cron->lastCall(), $flash));
        }
        if ($page === 'cron') {
            return $this->cronPage();
        }
        if ($page === 'add') {
            return $post ? $this->add($session) : $this->addForm('', '', 200);
        }
        $site = $this->store->find($this->request->query('id') ?? '');
        if ($site === null) {
            return $this->page('Not found', '<p>There is no such page or site.</p>', 404);
        }
        if ($page === 'site') {
            return $this->site($site, $flash);
        }
        if ($page === 'check' && $post) {
            $session['flash'] = $this->check($site);

            return Response::redirect('?page=site&id=' . $site->id);
        }
        if ($page === 'remove' && $post) {
            if ($this->request->post('sure') !== '1') {
                $session['flash'] = 'Tick the box to remove the site.';

                return Response::redirect('?page=site&id=' . $site->id);
            }
            $this->store->remove($site->id);
            $session['flash'] = "Removed \"$site->name\". Switch pairing off on the site too.";

            return Response::redirect('./');
        }

        return $this->page('Not found', '<p>There is no such page.</p>', 404);
    }

    private function cronPage(): Response
    {
        $base = substr($this->request->path, 0, (int) strrpos($this->request->path, '/'));
        $base = str_ends_with($base, '/cron') ? '' : $base;
        $address = ($this->request->https ? 'https://' : 'http://') . $this->request->header('host') . $base . $this->cron->path();
        $last = $this->cron->lastCall();
        $body = '<dl class="facts"><dt>Last call</dt><dd>' . Html::time($last) . '</dd><dt>Address</dt><dd><code>' . Html::e($address) . '</code></dd></dl>'
            . '<p>Let a cron job or a cron service call this address every few minutes. Keep it secret.</p>';

        return $this->page('Cron', $body, 200, 'cron');
    }

    private function site(Site $site, string $flash): Response
    {
        $now = time();
        $reading = $this->store->reading($site->id);
        $state = $reading->state($now);
        $inventory = $reading->inventory;
        $facts = [
            'State' => '<span class="state ' . $state->name . '">' . Html::e($state->value) . '</span>',
            'Connector' => Html::e($site->url),
            'Last attempt' => Html::time($reading->triedAt),
            'Last read' => Html::time($reading->readAt),
        ];
        if ($inventory !== null) {
            $memory = $inventory->memoryLimit < 0 ? 'no memory limit' : intdiv($inventory->memoryLimit, 1048576) . ' MB';
            $facts['System'] = Html::e("$inventory->system $inventory->version");
            $facts['PHP'] = Html::e($inventory->php) . ", $memory, $inventory->maxExecutionTime s";
            $facts['Updates looked up'] = Html::time($inventory->checkedAt);
            $facts['Pending'] = Html::e(Pending::summary($reading, $now));
        }
        $body = Html::notice($flash, 'ok') . Html::notice($reading->error) . '<dl>';
        foreach ($facts as $term => $value) {
            $body .= "<dt>$term</dt><dd>$value</dd>";
        }
        $body .= '</dl><form method="post" action="?page=check&amp;id=' . $site->id . '">' . Html::token($this->csrf) . '<button>Read now</button></form>';

        if ($inventory !== null) {
            foreach ($inventory->problems as $problem) {
                $body .= Html::notice("The update check had a problem: $problem", 'warning');
            }
            $pending = '';
            $all = '';
            foreach ($inventory->components as $c) {
                $cells = '<td>' . Html::e($c->kind) . '</td><th scope="row">' . Html::e($c->name) . '</th><td>' . Html::e($c->installed) . '</td>';
                $all .= "<tr>$cells<td>" . ($c->enabled ? 'yes' : 'no') . '</td></tr>';
                if ($c->offered !== null) {
                    $kind = Classifier::classify($inventory->system, $c)->value;
                    $pending .= "<tr><td><span class=\"kind $kind\">$kind</span></td>$cells<td>" . Html::e($c->offered) . '</td></tr>';
                }
            }
            $body .= '<h2>Pending updates</h2>' . ($pending === '' ? '<p>None listed.</p>'
                : '<div class="scroll"><table><thead><tr><th>Step</th><th>Kind</th><th>Name</th><th>Installed</th><th>Offered</th></tr></thead>'
                    . "<tbody>$pending</tbody></table></div>")
                . '<details><summary>Everything installed (' . count($inventory->components) . ')</summary>'
                . '<div class="scroll"><table><thead><tr><th>Kind</th><th>Name</th><th>Installed</th><th>Enabled</th></tr></thead>'
                . "<tbody>$all</tbody></table></div></details>";
        }
        $body .= '<h2>Remove</h2><form method="post" action="?page=remove&amp;id=' . $site->id . '">' . Html::token($this->csrf)
            . '<label class="check"><input type="checkbox" name="sure" value="1"> Forget this site and its secret</label>'
            . '<button class="danger">Remove the site</button></form>';

        return $this->page($site->name, $body);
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
        $warning = str_starts_with($site->url, 'http://') ? ' Warning: plain HTTP, what the site answers can be read and forged on the way.' : '';
        $session['flash'] = "Added, fingerprint {$pairing['fingerprint']}. " . $this->check($site) . $warning;

        return Response::redirect('?page=site&id=' . $site->id);
    }

    private function addForm(string $name, string $error, int $status): Response
    {
        return $this->page('Add a site', Html::notice($error)
            . '<p>Install the ThreadCare connector on the site, switch pairing on there and copy the pairing string.</p>'
            . '<form method="post" action="?page=add" class="card">' . Html::token($this->csrf)
            . '<label>Name<input name="name" required maxlength="100" value="' . Html::e($name) . '"></label>'
            . '<label>Pairing string<textarea name="pairing" rows="5" required autocomplete="off" spellcheck="false"></textarea></label>'
            . '<button>Add and read</button></form>', $status, 'add');
    }

    private function check(Site $site): string
    {
        $limit = min($this->request->maxExecutionTime > 0 ? $this->request->maxExecutionTime : 30, 50);
        $reading = (new Checker($this->store, ($this->transport)(max(2, $limit - 1))))->check($site, time());

        return $reading->failure === null ? 'The site was read.' : 'The site could not be read.';
    }

    private function page(string $title, string $body, int $status = 200, string $nav = ''): Response
    {
        return Html::page($title, $body, $this->csrf, $status, true, $nav);
    }
}
