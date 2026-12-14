<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use Closure;
use InvalidArgumentException;
use ThreadCare\Remote\ApiTransport;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Remote\Transport;
use ThreadCare\Updating\BackupRefused;
use ThreadCare\Updating\ThreadSafe\Client;
use ThreadCare\Updating\ThreadSafe\Connection;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;

/** The part "Backup" of the page System: the pairings with ThreadSafe. For a logged-in administrator only. */
final class BackupPage
{
    /** @param Closure(int): Transport $transport */
    public function __construct(
        private readonly ConnectionStore $connections,
        private readonly Closure $transport,
        private readonly Request $request,
        private readonly string $csrf,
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
        $form = '<form method="post" action="?page=system&amp;part=backup">' . Html::token($this->csrf);
        $body = Html::systemTabs('backup') . Html::notice($error) . Html::notice($ok, 'ok')
            . '<p>ThreadSafe can back up a site before ThreadCare updates it. There, under <em>System &gt; API</em>, make a client for ThreadCare with '
            . 'the profiles of your sites, and paste its pairing string here.</p>';
        foreach ($this->connections->all() as $c) {
            $profiles = '';
            foreach ($c->profiles as $p) {
                $profiles .= '<li>' . Html::e($p['name']) . ' <small>' . Html::e($p['site']) . '</small></li>';
            }
            $body .= '<section class="tile wide"><header><h2>' . Html::e($c->id) . '</h2></header><p>' . Html::e($c->url) . ', client ' . Html::e($c->client)
                . ', fingerprint <code>' . Html::e($c->fingerprint) . '</code></p><ul>' . ($profiles === '' ? '<li>No profiles</li>' : $profiles) . '</ul>'
                . $form . '<input type="hidden" name="read" value="' . Html::e($c->id) . '"><button>Read profiles again</button></form>'
                . $form . '<input type="hidden" name="remove" value="' . Html::e($c->id) . '"><label class="check"><input type="checkbox" name="sure" value="1"> '
                . 'Remove this connection</label><button class="danger">Remove</button></form></section>';
        }
        $body .= '<form method="post" action="?page=system&amp;part=backup" class="card">' . Html::token($this->csrf)
            . '<label>Name<input name="name" maxlength="50" value="threadsafe"></label>'
            . '<label>Pairing string<textarea name="pairing" rows="4" required autocomplete="off" spellcheck="false"></textarea></label>'
            . '<button>Pair</button></form>';

        return Html::page('System', $body, $this->csrf, $status, true, 'system');
    }
}
