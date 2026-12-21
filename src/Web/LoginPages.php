<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\Activity;
use ThreadCare\Activity\ActivityLog;
use InvalidArgumentException;
use RuntimeException;
use ThreadCare\Auth\AccountException;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\PasskeyStore;
use ThreadCare\Auth\PasskeyStoreException;
use ThreadCare\Auth\QrCode;
use ThreadCare\Auth\RecoveryCodes;
use ThreadCare\Auth\Totp;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Protocol\SecretFile;

/** Setting up the account, the password, the second factor. */
final class LoginPages
{
    private ?Response $response = null;

    public function __construct(
        private readonly string $data,
        private readonly AccountStore $account,
        private readonly TwoFactorStore $factor,
        private readonly Request $request,
    ) {
    }

    /** The first visit: whoever can read a file of the installation sets the password. */
    public function setup(): Response
    {
        $key = new SecretFile($this->data . '/setup-key.php');
        $secret = $key->readOrCreate();
        $error = '';
        $status = 200;
        if ($this->request->isPost()) {
            $password = (string) $this->request->post('password');
            $throttle = $this->throttle('setup');
            // the password is checked before the key, so that a typo costs no attempt
            if ($password !== (string) $this->request->post('repeat')) {
                [$error, $status] = ['The two passwords are not the same.', 400];
            } elseif (strlen($password) < AccountStore::MIN_PASSWORD_LENGTH) {
                [$error, $status] = ['The password must have at least ' . AccountStore::MIN_PASSWORD_LENGTH . ' characters.', 400];
            } elseif (($wait = $throttle->begin()) > 0) {
                [$error, $status] = ["Too many attempts. Try again in $wait seconds.", 429];
            } elseif (!hash_equals($secret, strtolower(trim((string) $this->request->post('key'))))) {
                $throttle->failed($this->request->remoteAddress, 'wrong setup key');
                [$error, $status] = ['That is not the key in the file.', 403];
            } else {
                try {
                    // passkeys of an account that is set up anew must not stay a way in (docs/PHASE5.md 3.4)
                    (new PasskeyStore($this->data . '/passkeys.json'))->removeAll();
                    $this->account->setPassword(AccountStore::DEFAULT_USER, $password);
                    $this->activity()->record('password.change', 'admin', $this->request->remoteAddress, ['via' => 'setup']);
                    $throttle->reset();
                    $key->delete();

                    return Response::redirect('?page=login');
                } catch (AccountException|PasskeyStoreException $e) {
                    [$error, $status] = [$e->getMessage(), 500];
                }
            }
        }

        return Html::page('Set up ThreadCare', $this->plainHttp() . Html::notice($error)
            . '<p>Open the file <code>setup-key.php</code> in the data directory of this installation (by FTP or the file manager of the host) '
            . 'and copy the 64 characters. This proves that the installation is yours.</p>'
            . '<form method="post" class="card">'
            . '<label>Key from the file<input name="key" required autocomplete="off"></label>'
            . '<label>New password (at least ' . AccountStore::MIN_PASSWORD_LENGTH . ' characters)<input type="password" name="password" required autocomplete="new-password"></label>'
            . '<label>The password again<input type="password" name="repeat" required autocomplete="new-password"></label>'
            . '<button>Set the password</button></form>', null, $status);
    }

    /** True for the right password; otherwise {@see loginForm()} tells what was wrong. */
    public function password(): bool
    {
        $throttle = $this->throttle('login');
        $wait = $throttle->begin();
        if ($wait > 0) {
            $this->response = $this->form("Too many attempts. Try again in $wait seconds.", 429);

            return false;
        }
        if (!$this->account->verify(AccountStore::DEFAULT_USER, (string) $this->request->post('password'))) {
            $throttle->failed($this->request->remoteAddress, 'wrong password');
            $this->response = $this->form('Wrong password.', 403);

            return false;
        }
        $throttle->reset();

        return true;
    }

    public function loginForm(): Response
    {
        return $this->response ?? $this->form('', 200);
    }

    /** The second factor: the answer that lets in, or null and {@see response()} is the page to show. */
    public function code(string $csrf): ?Response
    {
        $error = '';
        $status = 200;
        if ($this->request->isPost()) {
            $typed = trim((string) $this->request->post('code'));
            $throttle = $this->throttle('code');
            $wait = $throttle->begin();
            if ($wait > 0) {
                [$error, $status] = ["Too many attempts. Try again in $wait seconds.", 429];
            } elseif (RecoveryCodes::looksLike($typed)
                ? $this->factor->useRecoveryCode(AccountStore::DEFAULT_USER, $typed)
                : $this->factor->acceptCode(AccountStore::DEFAULT_USER, $typed, time())
            ) {
                $throttle->reset();

                return Response::redirect('./');
            } else {
                $throttle->failed($this->request->remoteAddress, 'wrong second factor');
                [$error, $status] = ['That code is not right, or it was used already.', 403];
            }
        }
        $this->response = Html::page('Second factor', Html::notice($error)
            . '<form method="post" class="card">' . Html::token($csrf)
            . '<label>Code of your authenticator app, or a recovery code<input name="code" required autofocus autocomplete="one-time-code"></label>'
            . '<button>Continue</button></form>', $csrf, $status);

        return null;
    }

    /**
     * Sets up the second factor. The page with the recovery codes is the answer that lets in.
     *
     * @param array<string, mixed> $session keeps the secret until a code proves that the app has it
     */
    public function enrol(array &$session): ?Response
    {
        /** @var string $csrf */
        $csrf = $session['csrf'];
        $secret = is_string($session['enrol'] ?? null) ? $session['enrol'] : Totp::newSecret();
        $session['enrol'] = $secret;
        $error = '';
        $status = 200;
        if ($this->request->isPost()) {
            $typed = trim((string) $this->request->post('code'));
            if (Totp::verify($secret, $typed, time()) !== null) {
                $codes = RecoveryCodes::generate();
                $this->factor->enable(AccountStore::DEFAULT_USER, $secret, $codes);
                // the code that proved the app cannot be used a second time
                $this->factor->acceptCode(AccountStore::DEFAULT_USER, $typed, time());
                $this->activity()->record('two-factor.on', 'admin', $this->request->remoteAddress);

                return Html::page('Recovery codes', '<p>Each of these codes replaces one code of the app, once. Keep them somewhere safe: '
                    . 'they are not shown again.</p><pre class="card">' . Html::e(implode("\n", $codes)) . '</pre>'
                    . '<p><a href="./">I have saved them, continue</a></p>', $csrf);
            }
            [$error, $status] = ['That code is not right. Check the time of the device.', 403];
        }
        try {
            $uri = Totp::uri($secret, AccountStore::DEFAULT_USER, $this->request->header('host') ?? '');
            $qr = QrCode::svg($uri, 'QR code for the authenticator app');
        } catch (InvalidArgumentException) {
            // too long for a QR code: the key below is enough
            $qr = '';
        }
        $this->response = Html::page('Set up the second factor', Html::notice($error)
            . '<p>ThreadCare needs a second factor. Scan this with an authenticator app, or type the key into it, then enter the code it shows.</p>'
            . $qr . '<p>Key: <code>' . Html::e(trim(chunk_split($secret, 4, ' '))) . '</code></p>'
            . '<form method="post" class="card">' . Html::token($csrf)
            . '<label>Code from the app<input name="code" required inputmode="numeric" autocomplete="one-time-code"></label>'
            . '<button>Switch it on</button></form>', $csrf, $status);

        return null;
    }

    public function response(): Response
    {
        return $this->response ?? throw new RuntimeException('No page was made.');
    }

    public function passkeyRefused(): Response
    {
        return $this->form('The passkey was not accepted.', 403);
    }

    private function form(string $error, int $status): Response
    {
        return Html::page('Log in', $this->plainHttp() . Html::notice($error)
            . '<form method="post" action="?page=login" class="card">'
            . '<label>Password<input type="password" name="password" required autofocus autocomplete="current-password"></label>'
            . '<button>Log in</button></form>' . $this->passkeyButton(), null, $status);
    }

    private function passkeyButton(): string
    {
        if (!(new PasskeyLogin($this->data, $this->request))->available()) {
            return '';
        }

        return '<form id="passkey-login" method="post" action="?page=passkey" class="card js-only">'
            . '<input type="hidden" name="step" value="options"><input type="hidden" name="id"><input type="hidden" name="clientDataJSON">'
            . '<input type="hidden" name="authenticatorData"><input type="hidden" name="signature"><input type="hidden" name="userHandle">'
            . '<p id="passkey-login-message" class="notice" role="alert" hidden></p>'
            . '<button>Log in with a passkey</button></form>';
    }

    private function plainHttp(): string
    {
        $local = in_array($this->request->remoteAddress, ['127.0.0.1', '::1'], true);

        return $this->request->https || $local ? ''
            : Html::notice('This connection is not encrypted: the password can be read on the way. Use https.', 'warning');
    }

    private function throttle(string $what): Throttle
    {
        return new Throttle($this->data . "/attempts-$what", $this->data . '/auth.log', null, $this->activity());
    }

    private function activity(): Activity
    {
        return new ActivityLog($this->data . '/activity.log');
    }
}
