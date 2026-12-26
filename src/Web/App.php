<?php

declare(strict_types=1);

namespace ThreadCare\Web;

use ThreadCare\Activity\ActivityLog;
use Closure;
use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Core\Version;
use ThreadCare\Mail\Mailer;
use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Release\Home;
use ThreadCare\Remote\Transport;
use ThreadCare\Rules\TimingStore;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\SiteStore;
use ThreadCare\Update\NewestRelease;
use ThreadCare\Update\PhpReleases;
use ThreadCare\Updating\RunStore;
use ThreadCare\Updating\ThreadSafe\ConnectionStore;

/**
 * The web interface: nothing is shown without the password and the second factor, and every change needs a POST with the token
 * of the session from a page of this site.
 */
final class App
{
    private const COOKIE = 'tc_session';
    private const THEME_COOKIE = 'tc_theme';
    private const MENU_COOKIE = 'tc_nav';
    /** Seconds after which a login ends even if it is in use. */
    private const LONGEST = 12 * 3600;

    private readonly Sessions $sessions;

    /** @var Closure(MailSettings, int): Mailer */
    private readonly Closure $mailer;

    /**
     * @param Closure(int): Transport $transport makes a transport with this timeout in seconds
     * @param Closure(MailSettings, int): Mailer|null $mailer
     */
    public function __construct(private readonly string $data, private readonly Closure $transport, ?Closure $mailer = null)
    {
        $this->mailer = $mailer ?? Notifier::mailer(...);
        $this->sessions = new Sessions($data . '/sessions', null, Sessions::IDLE, self::LONGEST);
    }

    public function handle(Request $request): Response
    {
        Html::theme($request->cookie(self::THEME_COOKIE));
        Html::menu($request->cookie(self::MENU_COOKIE));

        return $this->route($request)
            ->withHeader("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; font-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'")
            ->withHeader('X-Content-Type-Options: nosniff')
            ->withHeader('Referrer-Policy: same-origin')
            ->withHeader('Cache-Control: no-store');
    }

    private function route(Request $request): Response
    {
        $page = $request->query('page') ?? '';
        if ($request->isPost() && !Csrf::sameOrigin($request)) {
            return Html::page('Refused', Html::notice('This request did not come from this site.'), null, 403);
        }
        if (!is_dir($this->data) && !@mkdir($this->data, 0700, true) && !is_dir($this->data)) {
            return Html::page('Not set up', Html::notice('The data directory cannot be made. Give the web server write access to it.'), null, 500);
        }
        $account = new AccountStore($this->data . '/account.json');
        $factor = new TwoFactorStore($this->data . '/two-factor.json');
        $pages = new LoginPages($this->data, $account, $factor, $request);
        if (!$account->exists()) {
            return $pages->setup();
        }

        $token = $request->cookie(self::COOKIE);
        $session = $this->sessions->load($token);
        if ($token === null || $session === null || ($session['user'] ?? null) !== AccountStore::DEFAULT_USER) {
            if ($page === 'passkey' && $request->isPost()) {
                return $this->passkey($request, $pages);
            }
            if ($page !== '' && $page !== 'login') {
                return Response::redirect('?page=login');
            }
            if ($request->isPost() && $pages->password()) {
                return $this->begin($request, ['user' => AccountStore::DEFAULT_USER], Response::redirect('./'));
            }

            return $pages->loginForm();
        }

        /** @var string $csrf every session has one */
        $csrf = $session['csrf'];
        if ($request->isPost() && !Csrf::valid($request, $csrf)) {
            return Html::page('Refused', Html::notice('The form has expired. Go back, reload the page and send it again.'), null, 403);
        }
        if ($page === 'logout' && $request->isPost()) {
            $this->sessions->destroy($token);
            $this->activity()->record('logout', 'admin', $request->remoteAddress);

            return Response::redirect('?page=login')->withHeader($this->cookie($request, '', 'Max-Age=0; '));
        }

        if ($page === 'theme' && $request->isPost()) {
            return $this->chooseTheme($request);
        }
        if ($page === 'menu' && $request->isPost()) {
            return $this->keep($request, self::MENU_COOKIE, $request->post('menu') === 'collapsed' ? 'collapsed' : '');
        }

        if (($session['factor'] ?? false) !== true) {
            // no factor yet: nothing else is open until one is set up
            $done = $factor->isOn(AccountStore::DEFAULT_USER) ? $pages->code($csrf) : $pages->enrol($session);
            if ($done === null) {
                $this->sessions->update($token, $session);

                return $pages->response();
            }
            // a new token for the new rights
            $this->sessions->destroy($token);
            $this->activity()->record('login', 'admin', $request->remoteAddress, ['via' => 'password and code']);

            return $this->begin($request, ['user' => AccountStore::DEFAULT_USER, 'factor' => true], $done);
        }

        $store = new SiteStore($this->data);
        $updates = new RunPages($store, new RunStore($this->data), $this->data, $this->transport, $this->mailer, $request, $csrf);
        $sites = new SitePages($store, new Cron($this->data), new PhpReleases($this->data), $this->transport, $request, $csrf, $updates, new ActivityPage($updates->activity(), $store, new TimingStore($this->data), $updates->runs, $request, $csrf), Home::isInstalled() ? (new NewestRelease($this->data))->newer(Version::CURRENT) : null, $this->data);
        $response = match (true) {
            $page !== 'system' || $request->query('part') === 'cron' => $sites->handle($page, $session),
            $request->query('part') === 'automatic' => (new AutomaticPage($store, new TimingStore($this->data), new Cron($this->data), $request, $csrf, $updates->activity()))->handle(),
            $request->query('part') === 'backup' => (new BackupPage(new ConnectionStore($this->data), new SiteStore($this->data), $this->transport, $request, $csrf, $updates->activity()))->handle(),
            $request->query('part') === 'security' => (new SecurityPage($this->data, $this->sessions, $request, $csrf))->handle($session, $token),
            $request->query('part') === 'activity' => (new ActivityPage($updates->activity(), $store, new TimingStore($this->data), $updates->runs, $request, $csrf))->handle(),
            $request->query('part') === 'vulnerabilities' => (new SourcesPage($this->data, $request, $csrf, $updates->activity()))->handle(),
            $request->query('part') === 'update' => (new UpdatePage($this->data, Home::isInstalled() ? Home::base('') : null, $request, $csrf))->handle(),
            default => (new MailPage($this->data, $this->mailer, $request, $csrf))->handle(),
        };
        $this->sessions->update($token, $session);

        return $response;
    }

    /** @param array<string, mixed> $values */
    private function begin(Request $request, array $values, Response $response): Response
    {
        [$token, $session] = $this->sessions->create();
        $this->sessions->save($token, $values + $session);

        return $response->withHeader($this->cookie($request, $token));
    }

    /** The two requests of a login with a passkey; the second one makes a session with both factors. */
    private function passkey(Request $request, LoginPages $pages): Response
    {
        $login = new PasskeyLogin($this->data, $request);
        if ($request->post('step') === 'options') {
            [$answer, $challenge] = $login->options();

            return $challenge === '' ? $answer
                : $answer->withHeader($this->cookie($request, $challenge, 'Max-Age=' . LoginChallenge::SECONDS . '; ', LoginChallenge::COOKIE));
        }
        $over = $this->cookie($request, '', 'Max-Age=0; ', LoginChallenge::COOKIE);
        if (!$login->accepted()) {
            return $pages->passkeyRefused()->withHeader($over);
        }

        $this->activity()->record('login', 'admin', $request->remoteAddress, ['via' => 'a passkey']);

        return $this->begin($request, ['user' => AccountStore::DEFAULT_USER, 'factor' => true], Response::redirect('./')->withHeader($over));
    }

    private function activity(): ActivityLog
    {
        return new ActivityLog($this->data . '/activity.log');
    }

    private function chooseTheme(Request $request): Response
    {
        $theme = $request->post('theme');

        return $this->keep($request, self::THEME_COOKIE, $theme === 'light' || $theme === 'dark' ? $theme : '');
    }

    /** Keeps a choice of the looks in a cookie of its own, which outlives the login, and leads back to the page it was made on. */
    private function keep(Request $request, string $cookie, string $value): Response
    {
        // only the query of the page it came from, and only as ThreadCare writes its own: never another address
        $query = (string) parse_url($request->header('referer') ?? '', PHP_URL_QUERY);
        $back = preg_match('/^[A-Za-z0-9=&_-]+$/D', $query) === 1 ? "?$query" : './';

        return Response::redirect($back)->withHeader($this->cookie($request, $value, $value === '' ? 'Max-Age=0; ' : 'Max-Age=31536000; ', $cookie));
    }

    private function cookie(Request $request, string $value, string $extra = '', string $name = self::COOKIE): string
    {
        // only for the directory ThreadCare lies in
        $path = substr($request->path, 0, (int) strrpos($request->path, '/') + 1);
        $path = preg_match('#^/[A-Za-z0-9/._~-]*$#D', $path) === 1 ? $path : '/';

        // the script of the pages writes the looks itself; they are no secret
        $hidden = $name === self::COOKIE || $name === LoginChallenge::COOKIE ? 'HttpOnly; ' : '';

        return "Set-Cookie: $name=$value; Path=$path; {$extra}{$hidden}SameSite=Strict" . ($request->https ? '; Secure' : '');
    }
}
