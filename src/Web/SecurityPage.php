<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\ActivityLog;
use Closure;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\Base64Url;
use ThreadCare\Auth\CoseKey;
use ThreadCare\Auth\PasskeyException;
use ThreadCare\Auth\Passkeys;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\PasskeyStoreException;
use ThreadCare\Auth\StoredPasskey;

/**
 * *System > Security*: the passkeys, added, renamed and removed (docs/PHASE5.md 3.3). A passkey is made in two steps that only the script
 * of the page can do: `options` (the password again; makes a challenge and keeps it in the session, answers JSON) and `register` (the
 * answer of the device). Adding and removing ask for the password and end all other sessions.
 */
final class SecurityPage
{
    private const int CHALLENGE_SECONDS = 300;
    private const string URL = '?page=system&part=security';

    /** @var Closure(): int */
    private readonly Closure $clock;
    private readonly PasskeyStore $store;

    /** @param Closure(): int|null $clock for tests: the time in seconds */
    public function __construct(
        private readonly string $data,
        private readonly Sessions $sessions,
        private readonly Request $request,
        private readonly string $csrf,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->store = new PasskeyStore($data . '/passkeys.json', $this->clock);
    }

    /**
     * @param array<string, mixed> $session
     * @param string               $token   of this session, the one that stays
     */
    public function handle(array &$session, string $token): Response
    {
        if (!$this->request->isPost()) {
            return $this->page();
        }

        return match ($this->request->post('step')) {
            'options' => $this->options($session),
            'register' => $this->register($session, $token),
            'rename' => $this->rename(),
            'remove' => $this->remove($token),
            default => $this->page(),
        };
    }

    /** @param array<string, mixed> $session */
    private function options(array &$session): Response
    {
        try {
            $host = PasskeyHost::fromRequest($this->request);
            $ids = array_map(static fn ($c): string => $c->id, $this->store->credentials());
            $rpId = $this->store->rpId();
            $handle = $this->store->userHandle();
        } catch (PasskeyException|PasskeyStoreException $e) {
            return self::json(['error' => $e->getMessage()], 409);
        }
        if (CoseKey::supported() === []) {
            return self::json(['error' => 'This server\'s PHP has neither the openssl nor the sodium extension, so it cannot check a passkey.'], 409);
        }
        if (count($ids) >= PasskeyStore::MAX_PASSKEYS) {
            return self::json(['error' => 'There are ' . PasskeyStore::MAX_PASSKEYS . ' passkeys already. Remove one first.'], 409);
        }
        if ($rpId !== null && $rpId !== $host->rpId) {
            return self::json(['error' => "The passkeys that exist are bound to the host name $rpId. Open this page at that name to add one, or remove them."], 409);
        }
        $refused = $this->checkPassword();
        if ($refused !== null) {
            return self::json(['error' => $refused[0]], $refused[1]);
        }

        $challenge = Passkeys::newChallenge();
        $session['passkey'] = [
            'challenge' => Base64Url::encode($challenge),
            'handle' => Base64Url::encode($handle),
            'name' => (string) $this->request->post('name'),
            'since' => ($this->clock)(),
        ];

        return self::json(['options' => $host->relyingParty()->registrationOptions($challenge, $handle, AccountStore::DEFAULT_USER, $ids)]);
    }

    /**
     * The answer of the device. The challenge is used up whatever happens.
     *
     * @param array<string, mixed> $session
     */
    private function register(array &$session, string $token): Response
    {
        $pending = $session['passkey'] ?? null;
        unset($session['passkey']);
        if (!is_array($pending) || !is_string($pending['challenge'] ?? null) || !is_string($pending['handle'] ?? null) || !is_string($pending['name'] ?? null)
            || !is_int($pending['since'] ?? null) || ($this->clock)() - $pending['since'] > self::CHALLENGE_SECONDS) {
            return $this->page('The request has run out of time. Start again.', '', 409);
        }
        $answer = [
            'clientDataJSON' => (string) $this->request->post('clientDataJSON'),
            'attestationObject' => (string) $this->request->post('attestationObject'),
            'transports' => array_values(array_filter(explode(',', (string) $this->request->post('transports')))),
        ];
        try {
            $host = PasskeyHost::fromRequest($this->request);
            $credential = $host->relyingParty()->verifyRegistration(
                Base64Url::decode($pending['challenge']),
                $answer,
                array_map(static fn ($c): string => $c->id, $this->store->credentials()),
            );
            $this->store->add(AccountStore::DEFAULT_USER, $host->rpId, Base64Url::decode($pending['handle']), $credential, $pending['name'], $host->origin);
        } catch (PasskeyStoreException $e) {
            return $this->page($e->getMessage(), '', 409);
        } catch (PasskeyException $e) {
            // the reason names the check that failed and holds no data of the answer
            return $this->page('The passkey could not be added: ' . $e->getMessage(), '', 400);
        }
        $this->sessions->destroyExcept($token);
        $this->activity()->record('passkey.add', 'admin', $this->request->remoteAddress, ['device' => $pending['name']]);

        return $this->page('', 'The passkey is added.');
    }

    private function activity(): ActivityLog
    {
        return new ActivityLog($this->data . '/activity.log');
    }

    private function rename(): Response
    {
        try {
            $found = $this->store->rename(Base64Url::decode((string) $this->request->post('id')), (string) $this->request->post('name'));
        } catch (PasskeyException|PasskeyStoreException $e) {
            return $this->page($e->getMessage(), '', 409);
        }

        if ($found) {
            $this->activity()->record('passkey.rename', 'admin', $this->request->remoteAddress, ['device' => trim((string) $this->request->post('name'))]);
        }

        return $found ? $this->page('', 'The passkey is renamed.') : $this->page('There is no such passkey any more.', '', 404);
    }

    private function remove(string $token): Response
    {
        $refused = $this->checkPassword();
        if ($refused !== null) {
            return $this->page($refused[0], '', $refused[1]);
        }
        $id = Base64Url::decode((string) $this->request->post('id'));
        $device = '';
        foreach ($this->store->all() as $p) {
            if ($p->credential->id === $id) {
                $device = $p->name;
            }
        }
        try {
            $found = $this->store->remove($id);
        } catch (PasskeyException|PasskeyStoreException $e) {
            return $this->page($e->getMessage(), '', 409);
        }
        if (!$found) {
            return $this->page('There is no such passkey any more.', '', 404);
        }
        $this->sessions->destroyExcept($token);
        $this->activity()->record('passkey.remove', 'admin', $this->request->remoteAddress, ['device' => $device]);

        return $this->page('', 'The passkey is removed.');
    }

    /** @return array{string, int}|null why the password in the form does not do, and the status for that */
    private function checkPassword(): ?array
    {
        $throttle = new Throttle($this->data . '/attempts-confirm', $this->data . '/auth.log', null, $this->activity());
        $wait = $throttle->begin();
        if ($wait > 0) {
            return ["Too many attempts. Try again in $wait seconds.", 429];
        }
        if (!(new AccountStore($this->data . '/account.json'))->verify(AccountStore::DEFAULT_USER, (string) $this->request->post('password'))) {
            $throttle->failed($this->request->remoteAddress, 'wrong password on the passkeys');

            return ['Wrong password.', 403];
        }
        $throttle->reset();

        return null;
    }

    private function page(string $error = '', string $ok = '', int $status = 200): Response
    {
        $body = Html::systemTabs('security') . Html::notice($error) . Html::notice($ok, 'ok')
            . '<p>A passkey lets you log in without password and code: your device asks for its PIN, finger or face. The password with the code keeps working.</p>';
        try {
            $passkeys = $this->store->all();
            $rpId = $this->store->rpId();
        } catch (PasskeyStoreException $e) {
            return Html::page('System', $body . Html::notice($e->getMessage() . ' "bin/threadcare admin passkey remove-all" removes the file; the password login is not affected.'), $this->csrf, $status, true, 'system');
        }

        // why none can be added here, or an empty text
        $unable = CoseKey::supported() === [] ? 'This server\'s PHP has neither the openssl nor the sodium extension, so it cannot check a passkey.' : '';
        try {
            $host = PasskeyHost::fromRequest($this->request);
            if ($unable === '' && $rpId !== null && $rpId !== $host->rpId) {
                $unable = "These passkeys are bound to the host name $rpId: they work only there.";
            }
        } catch (PasskeyException $e) {
            $unable = $unable ?: $e->getMessage();
        }
        $can = $unable === '' && count($passkeys) < PasskeyStore::MAX_PASSKEYS;

        $tiles = '';
        foreach ($passkeys as $p) {
            $tiles .= $this->tile($p);
        }
        if ($passkeys === [] && $can) {
            $tiles = '<button type="button" class="tile new js-only" popovertarget="edit-add">Add a passkey</button>';
        }
        $body .= Html::notice($unable, 'warning') . '<noscript><p class="notice warning">Adding a passkey needs JavaScript.</p></noscript>'
            . '<div class="tiles one">' . $tiles . '</div>';
        $add = '';
        if ($can) {
            $add = '<div class="actions"><button type="button" class="js-only" popovertarget="edit-add">Add a passkey</button></div>';
            $body .= '<div popover id="edit-add" class="editor"><h2>Add a passkey</h2>'
                . '<form id="passkey-add" method="post" action="' . Html::e(self::URL) . '">' . Html::token($this->csrf)
                . '<input type="hidden" name="step" value="options"><input type="hidden" name="clientDataJSON">'
                . '<input type="hidden" name="attestationObject"><input type="hidden" name="transports">'
                . '<label>Name (which device is it?)<input name="name" maxlength="' . PasskeyStore::MAX_NAME . '" autocomplete="off"></label>'
                . '<label>Your password<input type="password" name="password" autocomplete="current-password" required></label>'
                . '<p id="passkey-message" class="notice" role="alert" hidden></p>'
                . '<div class="row"><button type="submit">Add the passkey</button>' . self::cancel('add') . '</div></form></div>';
        }

        return Html::page('System', $body, $this->csrf, $status, true, 'system', $add);
    }

    private function tile(StoredPasskey $p): string
    {
        $id = Base64Url::encode($p->credential->id);
        $key = substr(hash('sha256', $id), 0, 12);
        $hidden = '<input type="hidden" name="id" value="' . Html::e($id) . '">';
        $remove = 'remove-' . $key;

        return '<section class="tile connection"><header><h2>' . Html::e($p->name) . ' ' . Html::pen('name-' . $key, 'Rename ' . $p->name) . '</h2>'
            . '<small>' . Html::e($p->kind()) . '</small></header>'
            . '<p>Added ' . Html::e(substr($p->created, 0, 10)) . ', '
            . ($p->lastUsed === null ? 'not used yet' : 'last used ' . Html::e(substr($p->lastUsed, 0, 10))) . '</p>'
            . '<div class="row"><button type="button" class="link" popovertarget="edit-' . $remove . '">Remove</button></div>'
            . Html::editor('name-' . $key, 'Rename the passkey', self::URL,
                '<input type="hidden" name="step" value="rename">' . $hidden
                . '<label>Name<input name="name" maxlength="' . PasskeyStore::MAX_NAME . '" value="' . Html::e($p->name) . '" required></label>', $this->csrf)
            . '<div popover id="edit-' . $remove . '" class="editor"><h2>Remove ' . Html::e($p->name) . '</h2>'
            . '<p>It cannot log in afterwards. The device keeps its copy until you delete it there.</p>'
            . '<form method="post" action="' . Html::e(self::URL) . '">' . Html::token($this->csrf)
            . '<input type="hidden" name="step" value="remove">' . $hidden
            . '<label>Your password<input type="password" name="password" autocomplete="current-password" required></label>'
            . '<div class="row"><button class="danger">Remove this passkey</button>' . self::cancel($remove) . '</div></form></div></section>';
    }

    private static function cancel(string $id): string
    {
        return '<button type="button" class="link" popovertarget="edit-' . $id . '" popovertargetaction="hide">Cancel</button>';
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type: application/json; charset=utf-8'], json_encode($data, JSON_THROW_ON_ERROR));
    }
}
