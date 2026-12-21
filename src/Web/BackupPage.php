<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\Activity;
use ThreadCare\Activity\NullActivity;
use Closure;
use InvalidArgumentException;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Remote\Transport;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\BackupRefused;
use ThreadCare\Updating\ThreadSafe\Client;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;
use ThreadCare\Updating\ThreadSafe\ThreadSafeBackups;

/** The part "Backup" of the page System: the pairings with ThreadSafe. For a logged-in administrator only. */
final class BackupPage
{
    /** @param Closure(int): Transport $transport */
    public function __construct(
        private readonly ConnectionStore $connections,
        private readonly SiteStore $sites,
        private readonly Closure $transport,
        private readonly Request $request,
        private readonly string $csrf,
        private readonly Activity $activity = new NullActivity(),
    ) {
    }

    public function handle(): Response
    {
        if (!$this->request->isPost()) {
            return $this->page('', '', 200);
        }
        if ($this->request->post('remove') !== null) {
            if ($this->request->post('sure') !== '1') {
                return $this->page('Tick the box to remove the connection.', '', 400);
            }
            $this->connections->remove((string) $this->request->post('remove'));
            $this->activity->record('system.backup-connection', 'admin', $this->request->remoteAddress, ['action' => 'removed']);

            return $this->page('', 'Removed. Sites that used it have no backup source now; remove the client in ThreadSafe too.', 200);
        }
        $old = $this->connections->find((string) $this->request->post('read'));
        try {
            $connection = $old ?? Connection::pair(
                $this->connections->freeId((string) $this->request->post('name')),
                (string) $this->request->post('pairing'),
            );
            $connection = $connection->withProfiles((new Client($connection, $this->api()))->profiles());
        } catch (InvalidArgumentException | BackupRefused | ReadFailed $e) {
            return $this->page($e->getMessage(), '', 400);
        }
        $this->connections->save($connection);
        $this->activity->record('system.backup-connection', 'admin', $this->request->remoteAddress, ['action' => $old === null ? 'paired' : 'profiles read']);
        $plain = str_starts_with($connection->url, 'http://') ? ' Warning: plain HTTP.' : '';

        return $this->page('', ($old === null ? "Paired, fingerprint $connection->fingerprint." : 'The profiles were read.') . $plain
            . ' Choose a profile for a site on its page, under Updates.', 200);
    }

    private function api(): ApiTransport
    {
        $transport = ($this->transport)(30);

        return $transport instanceof ApiTransport ? $transport : new StreamTransport(30);
    }

    private function page(string $error, string $ok, int $status): Response
    {
        $connections = $this->connections->all();
        $body = Html::systemTabs('backup') . Html::notice($error) . Html::notice($ok, 'ok')
            . '<p>ThreadSafe can back up a site before ThreadCare updates it. There, under <em>System &gt; API</em>, make a client for ThreadCare with '
            . 'the profiles of your sites, and add it here with its pairing string.</p>';
        $tiles = '';
        foreach ($connections as $c) {
            $tiles .= $this->tile($c, count($connections) === 1);
        }
        if ($connections === []) {
            $tiles = '<button type="button" class="tile new" popovertarget="edit-connect">Add a connection</button>';
        }
        $body .= '<div class="tiles one">' . $tiles . '</div>'
            . '<div popover id="edit-connect" class="editor"><h2>Add a connection to ThreadSafe</h2>' . $this->form()
            . '<label>Name<input name="name" maxlength="50" value="threadsafe"></label>'
            . '<label>Pairing string<textarea name="pairing" rows="4" required autocomplete="off" spellcheck="false"></textarea></label>'
            . '<div class="row"><button>Pair</button>' . self::cancel('connect') . '</div></form></div>';
        $add = '<div class="actions"><button type="button" popovertarget="edit-connect">Add a connection</button></div>';

        return Html::page('System', $body, $this->csrf, $status, true, 'system', $add);
    }

    private function tile(Connection $c, bool $open): string
    {
        $users = [];
        foreach ($this->sites->all() as $site) {
            $users[$site->backup][] = $site->name;
        }
        $profiles = '';
        $used = 0;
        foreach ($c->profiles as $p) {
            $by = $users[ThreadSafeBackups::setting($c->id, $p['id'])] ?? [];
            $used += $by === [] ? 0 : 1;
            $profiles .= '<tr><th scope="row">' . Html::e($p['name']) . '</th><td>' . Html::e($p['site']) . '</td>'
                . '<td>' . ($by === [] ? '<small>free</small>' : Html::e(implode(', ', $by))) . '</td></tr>';
        }
        $count = count($c->profiles);
        $list = $count === 0 ? '<p>No profiles</p>'
            : '<details' . ($open ? ' open' : '') . "><summary>$count " . ($count === 1 ? 'profile' : 'profiles') . ", $used in use</summary>"
                . "<table><thead><tr><th>Profile</th><th>Path</th><th>Used by</th></tr></thead><tbody>$profiles</tbody></table></details>";
        $remove = 'remove-' . Html::e($c->id);

        return '<section class="tile connection"><header><h2>' . Html::e($c->id) . '</h2><small>ThreadSafe</small></header>'
            . '<p>' . Html::e($c->url) . ' <small>client ' . Html::e($c->client) . ', fingerprint <code>' . Html::e($c->fingerprint) . '</code></small></p>'
            . $list
            . '<div class="row">' . $this->form() . '<input type="hidden" name="read" value="' . Html::e($c->id) . '"><button>Read profiles again</button></form>'
            . '<button type="button" class="link" popovertarget="edit-' . $remove . '">Remove</button></div>'
            . '<div popover id="edit-' . $remove . '" class="editor"><h2>Remove ' . Html::e($c->id) . '</h2>'
            . '<p>Sites that use it have no backup source afterwards.</p>' . $this->form()
            . '<input type="hidden" name="remove" value="' . Html::e($c->id) . '"><input type="hidden" name="sure" value="1">'
            . '<div class="row"><button class="danger">Remove this connection</button>' . self::cancel($remove) . '</div></form></div></section>';
    }

    private function form(): string
    {
        return '<form method="post" action="?page=system&amp;part=backup">' . Html::token($this->csrf);
    }

    private static function cancel(string $id): string
    {
        return '<button type="button" class="link" popovertarget="edit-' . $id . '" popovertargetaction="hide">Cancel</button>';
    }
}
