<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\ActivityLog;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\RecoveryCodes;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Core\Version;
use ThreadCare\Release\Fetch;
use ThreadCare\Release\HealthCheck;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\SelfUpdate;
use ThreadCare\Release\Signature;
use ThreadCare\Update\NewestRelease;

/**
 * System > Update: another release of ThreadCare from a file the person brings (docs/PHASE4.md 2.5). A release is code that will
 * run here, so beginning an update and going back ask for the password and the second factor again: a session alone is not enough.
 */
final class UpdatePage
{
    /**
     * @param string|null $home the home of the installation, or null when ThreadCare runs from a clone
     */
    public function __construct(
        private readonly string $data,
        private readonly ?string $home,
        private readonly Request $request,
        private readonly string $csrf,
        private readonly string $publicKey = Signature::PUBLIC_KEY,
    ) {
    }

    public function handle(): Response
    {
        if ($this->home === null) {
            return $this->page('<p>ThreadCare ' . Html::e(Version::CURRENT) . ' runs from a clone of its repository. It is updated there, with <code>git pull</code> and <code>composer install</code>.</p>');
        }
        $scheme = $this->request->https ? 'https://' : 'http://';
        $path = rtrim($this->request->path, '/') . '/';
        $path = str_ends_with($path, '/index.php/') ? substr($path, 0, -10) : $path;
        $update = new SelfUpdate($this->home, $this->data, HealthCheck::web($this->data, $scheme . ($this->request->header('host') ?? 'localhost') . $path));
        $error = '';
        if ($this->request->isPost()) {
            try {
                return $this->act($update);
            } catch (PackageException $e) {
                $error = $e->getMessage();
                $this->activity()->record('self-update.failed', 'admin', $this->request->remoteAddress, ['reason' => $error]);
            }
        }

        return $this->page(Html::notice($error) . $this->body($update, $this->home, $error === ''), $error === '' ? 200 : 422);
    }

    private function act(SelfUpdate $update): Response
    {
        $check = $this->request->post('unchecked') === null;
        switch ($this->request->post('step')) {
            case 'begin':
                $this->confirm();
                $package = $this->package($update);
                // where there is a key, only a signed package comes in through the web; without one the sum is what there is
                $sum = is_file($this->publicKey)
                    ? Signature::sumOf($package, $this->request->files['signature'] ?? "$package.sig", (string) file_get_contents($this->publicKey))
                    : (string) $this->request->post('sha256');
                $update->prepare($package, $sum, $this->request->post('downgrade') !== null);
                $this->activity()->record('self-update.staged', 'admin', $this->request->remoteAddress);
                break;
            case 'fetch':
                $this->confirm();
                $this->fetch($update);
                $this->activity()->record('self-update.staged', 'admin', $this->request->remoteAddress);
                break;
            case 'check':
                if (!(new NewestRelease($this->data))->ask(time())) {
                    return $this->page(Html::notice('GitHub gave no answer. Try again later.') . $this->body($update, (string) $this->home, false), 422);
                }
                break;
            case 'continue':
                $update->step();
                break;
            case 'cancel':
                $update->cancel();
                break;
            case 'apply':
                $version = $update->apply($check);
                $this->activity()->record('self-update.switch', 'admin', $this->request->remoteAddress, ['version' => $version]);

                return $this->switched($version);
            case 'rollback':
                $this->confirm();

                $version = $update->rollback($check);
                $this->activity()->record('self-update.rollback', 'admin', $this->request->remoteAddress, ['version' => $version]);

                return $this->switched($version);
        }

        return Response::redirect('?page=system&part=update');
    }

    private function activity(): ActivityLog
    {
        return new ActivityLog($this->data . '/activity.log');
    }

    /** Gets the newest release with its signature and prepares it like an uploaded package. */
    private function fetch(SelfUpdate $update): void
    {
        $version = (new NewestRelease($this->data))->newer(Version::CURRENT);
        if ($version === null || !is_file($this->publicKey)) {
            throw new PackageException('There is nothing to fetch.');
        }
        $target = $this->data . '/threadcare-fetched.zip';
        try {
            $sum = (new Fetch((string) file_get_contents($this->publicKey)))->package($version, $target);
            // an older package is signed too: what arrived must be the version that was asked for
            if ($update->prepare($target, $sum) !== $version) {
                $update->cancel();
                throw new PackageException('The package is of another version than was asked for. It was not used.');
            }
        } finally {
            @unlink($target);
        }
    }

    /** Throws unless the form carries the password and a code of the second factor. */
    private function confirm(): void
    {
        $throttle = new Throttle($this->data . '/attempts-confirm', $this->data . '/auth.log', null, $this->activity());
        $wait = $throttle->begin();
        if ($wait > 0) {
            throw new PackageException("Too many attempts. Try again in $wait seconds.");
        }
        $code = trim((string) $this->request->post('code'));
        $factor = new TwoFactorStore($this->data . '/two-factor.json');
        $right = (new AccountStore($this->data . '/account.json'))->verify(AccountStore::DEFAULT_USER, (string) $this->request->post('password'))
            && (RecoveryCodes::looksLike($code)
                ? $factor->useRecoveryCode(AccountStore::DEFAULT_USER, $code)
                : $factor->acceptCode(AccountStore::DEFAULT_USER, $code, time()));
        if (!$right) {
            $throttle->failed($this->request->remoteAddress, 'wrong password or code before an update');

            throw new PackageException('The password or the code is not right. A code works once: if you have just used it, wait for the next one.');
        }
        $throttle->reset();
    }

    private function package(SelfUpdate $update): string
    {
        $uploaded = $this->request->files['package'] ?? null;
        if ($uploaded !== null) {
            return $uploaded;
        }
        $name = (string) $this->request->post('file');
        if (!in_array($name, $update->packages(), true)) {
            throw new PackageException('Choose a file: upload it, or pick one that lies in the updates directory. An upload that is larger than the host allows arrives as nothing.');
        }

        return $this->home . '/updates/' . $name;
    }

    private function switched(string $version): Response
    {
        // this answer is still made by the release that was replaced
        return $this->page(Html::notice("ThreadCare $version is in place.", 'ok') . '<p><a href="?page=system&amp;part=update">Continue with ThreadCare ' . Html::e($version) . '</a></p>');
    }

    /** @param bool $auto whether unpacking may carry on by itself; not after an error, which would repeat for ever */
    private function body(SelfUpdate $update, string $home, bool $auto): string
    {
        $token = Html::token($this->csrf);
        $unchecked = '<label class="check"><input type="checkbox" name="unchecked" value="1"> Do not start the new version to check it (only for a host that cannot reach its own address)</label>';
        $pending = $update->pending();
        if ($pending !== null) {
            $cancel = '<form method="post">' . $token . '<input type="hidden" name="step" value="cancel"><p><button class="link">Cancel this update</button></p></form>';
            if ($pending['next'] < $pending['total']) {
                return '<p>Unpacking ThreadCare ' . Html::e($pending['version']) . ': ' . $pending['next'] . ' of ' . $pending['total'] . ' files.</p>'
                    . '<form method="post"' . ($auto && $pending['next'] > 0 ? ' data-auto' : '') . '>' . $token . '<input type="hidden" name="step" value="continue"><p><button>' . ($pending['next'] > 0 ? 'Continue' : 'Unpack') . '</button></p></form>' . $cancel;
            }

            return '<p>ThreadCare ' . Html::e($pending['version']) . ' is verified and unpacked. ThreadCare ' . Html::e(Version::CURRENT) . ' stays on the host, so that you can go back.</p>'
                . '<form method="post" class="card full">' . $token . '<input type="hidden" name="step" value="apply">' . $unchecked . '<button>Switch to ' . Html::e($pending['version']) . '</button></form>' . $cancel;
        }

        $again = '<label>Your password<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<label>Code of your authenticator app, or a recovery code<input name="code" required autocomplete="one-time-code"></label>';
        $options = '';
        foreach ($update->packages() as $name) {
            $options .= '<option>' . Html::e($name) . '</option>';
        }
        $release = new NewestRelease($this->data);
        $newer = $release->newer(Version::CURRENT);
        $asked = $release->askedAt();
        $html = '<p>This is ThreadCare ' . Html::e(Version::CURRENT) . '.</p>'
            . '<form method="post" class="card full">' . $token . '<input type="hidden" name="step" value="check"><h2>A newer release</h2>'
            . '<p>' . ($newer === null ? ($asked === null ? 'GitHub has not been asked yet.' : 'No newer release is known.') : '<strong>ThreadCare ' . Html::e($newer) . ' is available.</strong>')
            . ($asked === null ? '' : ' Last asked: ' . Html::time($asked) . '.') . '</p>'
            . '<button data-busy="Asking…">Check for a newer version</button></form>';
        if ($newer !== null && is_file($this->publicKey)) {
            $html .= '<form method="post" class="card full">' . $token . '<input type="hidden" name="step" value="fetch">'
                . '<p>ThreadCare downloads the release from GitHub and uses it only if its signature fits. You switch to it afterwards.</p>'
                . $again . '<button data-busy="Downloading…">Get ' . Html::e($newer) . '</button></form><h2>By hand</h2>';
        }
        $signed = is_file($this->publicKey);
        $html .= ($signed
                ? '<p>Download <code>threadcare-X.Y.Z.zip</code> and <code>threadcare-X.Y.Z.zip.sig</code> from the page of the release. Only a signed package is accepted here.</p>'
                : '<p>Download <code>threadcare-X.Y.Z.zip</code> from the page of the release, and copy the SHA-256 shown there.</p>')
            . '<form method="post" class="card full" enctype="multipart/form-data">' . $token . '<input type="hidden" name="step" value="begin">'
            . '<label>The package (this host accepts uploads up to ' . Html::e((string) ini_get('upload_max_filesize')) . ')<input type="file" name="package" accept=".zip"></label>'
            . ($options === '' ? '<p>Or put the file into <code>' . Html::e($home) . '/updates/</code> and reload this page.</p>' : '<label>Or a file from <code>' . Html::e($home) . '/updates/</code><select name="file"><option value="">-</option>' . $options . '</select></label>')
            . ($signed
                ? '<label>Its signature' . ($options === '' ? '' : ' (not needed if the <code>.sig</code> file lies beside the package in <code>updates/</code>)') . '<input type="file" name="signature" accept=".sig"></label>'
                : '<label>SHA-256<input name="sha256" required maxlength="80" autocomplete="off" spellcheck="false"></label>')
            . '<label class="check"><input type="checkbox" name="downgrade" value="1"> It may be older than what runs now</label>'
            . $again . '<button>Verify the package</button></form>';
        $previous = $update->previous();
        if ($previous !== null) {
            $html .= '<h2>Go back</h2><p>ThreadCare ' . Html::e($previous) . ' is still on this host.</p>'
                . '<form method="post" class="card full">' . $token . '<input type="hidden" name="step" value="rollback">' . $again . $unchecked . '<button>Go back to ' . Html::e($previous) . '</button></form>';
        }

        return $html;
    }

    private function page(string $body, int $status = 200): Response
    {
        return Html::page('System', Html::systemTabs('update') . $body, $this->csrf, $status, true, 'system');
    }
}
