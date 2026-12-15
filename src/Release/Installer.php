<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use Throwable;

/**
 * The web installer (docs/PHASE4.md 2.3): the pages and the steps of `threadcare-install.php`, the one file that is also a ZIP. It
 * asks for a key that only a person with access to the files can read, shows what the host allows (the {@see Preflight}), unpacks
 * the release into a new home in steps that watch the time, lays out the home, the launcher and the stub, writes the pointer, looks
 * whether the address answers, and removes itself. Every request carries the key; nothing is kept in a session.
 */
final class Installer
{
    public const string KEY_FILE = 'threadcare-install-key.php';
    public const string STATE = 'install-state.json';
    public const float BUDGET = 2.5;

    private readonly ZipReader $zip;
    private readonly Manifest $manifest;
    /** @var callable(string): ?string */
    private $probe;

    /**
     * @param string $docroot the directory the installer lies in, which becomes the document root of ThreadCare
     * @param string $package the bytes of the installer file, or of a plain release ZIP
     * @param string|null $self the installer file, which removes itself at the end
     * @param (callable(string): ?string)|null $probe fetches an address and returns the body, or null; the default is a stream
     */
    public function __construct(
        private readonly string $docroot,
        string $package,
        private readonly ?string $self = null,
        ?callable $probe = null,
        private readonly float $budget = self::BUDGET,
    ) {
        $this->zip = ZipReader::fromBytes($package);
        $this->manifest = Manifest::of($this->zip);
        $this->probe = $probe ?? static function (string $url): ?string {
            $context = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true], 'ssl' => ['verify_peer' => true]]);
            $body = @file_get_contents($url, false, $context);

            return $body === false ? null : $body;
        };
    }

    public static function main(string $file): int
    {
        $installer = new self(dirname($file), (string) file_get_contents($file), $file);
        [$status, $html] = $installer->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_POST, $_SERVER);
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo $html;

        return 0;
    }

    /**
     * @param array<mixed> $post
     * @param array<mixed> $server
     * @return array{int, string} the status and the page
     */
    public function handle(string $method, array $post, array $server): array
    {
        $key = $this->key();
        if ($key === null) {
            return [500, $this->page('Cannot start', '<p class="bad">The installer could not write its key file <code>' . self::e(self::KEY_FILE) . '</code> next to itself. Make this directory writable for PHP, or create the file by hand: it holds the line <code>ThreadCare installer key: </code> followed by a secret of your choice.</p>')];
        }
        $given = is_string($post['key'] ?? null) ? $post['key'] : '';
        if ($method !== 'POST') {
            return [200, $this->keyPage($server)];
        }
        if ($given === '' || !hash_equals($key, $given)) {
            usleep(700000);

            return [403, $this->keyPage($server, 'That is not the key.')];
        }
        $step = is_string($post['step'] ?? null) ? $post['step'] : 'check';
        $home = is_string($post['home'] ?? null) && $post['home'] !== '' ? rtrim(str_replace('\\', '/', $post['home']), '/') : $this->proposedHome();

        try {
            return match ($step) {
                'install', 'continue' => $this->install($key, $home, $server, $step === 'install'),
                default => [200, $this->checkPage($key, $home)],
            };
        } catch (Throwable $e) {
            $this->discard($home);

            return [500, $this->page('The installation stopped', '<p class="bad">' . self::e($e->getMessage()) . '</p><p>What was made so far was removed again, except the home directory itself if it was new and is empty. Fix the cause and start again.</p>' . $this->form($key, $home, 'check', 'Start again'))];
        }
    }

    /**
     * @param array<mixed> $server
     * @return array{int, string}
     */
    private function install(string $key, string $home, array $server, bool $fresh): array
    {
        $state = $this->state($home);
        if ($fresh || $state === null) {
            $this->begin($home);
            $state = ['version' => $this->manifest->version, 'next' => 0];
            $this->saveState($home, $state);
        } elseif ($state['version'] !== $this->manifest->version) {
            throw new PackageException('The unfinished installation in that home is of another version.');
        }

        $names = array_keys($this->zip->files());
        sort($names, SORT_STRING);
        $partial = $home . '/releases/' . $this->manifest->version . '.partial';
        $started = microtime(true);
        $next = $state['next'];
        // at least one file per request, so that a host that is slower than the budget still gets there
        while ($next < count($names) && ($next === $state['next'] || microtime(true) - $started < $this->budget)) {
            $name = $names[$next];
            $entry = $this->zip->find($name) ?? throw new PackageException("Missing in the package: $name");
            $target = $partial . '/' . $name;
            is_dir(dirname($target)) || @mkdir(dirname($target), 0755, true);
            if (@file_put_contents($target, $this->zip->contents($entry)) === false) {
                throw new PackageException("Cannot write $target");
            }
            @chmod($target, $entry->mode);
            $next++;
        }
        if ($next < count($names)) {
            $this->saveState($home, ['version' => $state['version'], 'next' => $next]);

            return [200, $this->page('Installing', '<p>Unpacked ' . $next . ' of ' . count($names) . ' files.</p>' . $this->form($key, $home, 'continue', 'Continue', true))];
        }

        return $this->finish($home, $server);
    }

    /** The checks before the first file is written; throws what stops the installation. */
    private function begin(string $home): void
    {
        $data = $home . '/data';
        $checks = Preflight::run(Preflight::facts($home, $data), $home, $data);
        if (!Preflight::ready($checks)) {
            throw new PackageException('This host cannot run ThreadCare yet; the page before this one says why.');
        }
        foreach (['index.php', 'index.html', '.htaccess'] as $file) {
            if (file_exists($this->docroot . '/' . $file)) {
                throw new PackageException("This directory already has a $file. Put the installer into an empty directory: it becomes the document root of ThreadCare.");
            }
        }
        if (is_file($home . '/' . Home::POINTER)) {
            throw new PackageException("ThreadCare is installed in $home already; update it from its System page.");
        }
        $problems = $this->manifest->problems($this->zip);
        if ($problems !== []) {
            throw new PackageException('The package inside the installer is damaged (' . implode(', ', array_slice($problems, 0, 3)) . '). Download the installer again.');
        }
        if (!is_dir($home) && !@mkdir($home, 0755, true)) {
            throw new PackageException("Cannot make $home");
        }
        if ($this->inside($home)) {
            $this->closeHome($home);
        }
        @mkdir($home . '/releases', 0755);
        if (!is_dir($home . '/releases') || !is_writable($home . '/releases')) {
            throw new PackageException("Cannot write in $home/releases");
        }
        $this->removeTree($home . '/releases/' . $this->manifest->version . '.partial');
    }

    /**
     * @param array<mixed> $server
     * @return array{int, string}
     */
    private function finish(string $home, array $server): array
    {
        $version = $this->manifest->version;
        $release = Home::releasePath($home, $version);
        $this->removeTree($release);
        if (!@rename($release . '.partial', $release)) {
            throw new PackageException("Cannot move the unpacked release into place: $release");
        }
        foreach (['data' => 0700, 'updates' => 0755, 'bin' => 0755] as $directory => $mode) {
            is_dir("$home/$directory") || @mkdir("$home/$directory", $mode);
            if (!is_dir("$home/$directory")) {
                throw new PackageException("Cannot make $home/$directory");
            }
        }
        $launcher = (string) @file_get_contents($release . '/stub/threadcare');
        $stub = Home::stub((string) @file_get_contents($release . '/stub/index.php'), $home);
        $htaccess = (string) @file_get_contents($release . '/public/.htaccess');
        $base = rtrim(str_replace('\\', '/', dirname(is_string($server['SCRIPT_NAME'] ?? null) ? $server['SCRIPT_NAME'] : '/')), '/');
        if ($base !== '') {
            $htaccess = (string) preg_replace('/^(\s*)RewriteEngine On\s*$/m', "$1RewriteEngine On\n$1RewriteBase $base/", $htaccess, 1);
        }
        foreach ([[$home . '/bin/threadcare', $launcher, 0755], [$this->docroot . '/index.php', $stub, 0644], [$this->docroot . '/.htaccess', $htaccess, 0644]] as [$path, $text, $mode]) {
            if ($text === '' || @file_put_contents($path, $text) === false) {
                throw new PackageException("Cannot write $path");
            }
            @chmod($path, $mode);
        }
        Home::activate($home, $version);
        @unlink($home . '/' . self::STATE);

        $url = $this->address($server);
        $answer = ($this->probe)($url);
        $checked = $answer === null
            ? '<p class="warn">The installer could not ask its own address (' . self::e($url) . '). That is common on hosts that do not reach themselves. Open the address yourself.</p>'
            : (str_contains($answer, 'Set up ThreadCare')
                ? '<p class="ok">The address answers with the setup page of ThreadCare.</p>'
                : '<p class="bad">The address (' . self::e($url) . ') answers, but not with the setup page. Look at the log of the web server.</p>');

        $gone = $this->self === null || @unlink($this->self);
        $keyGone = @unlink($this->docroot . '/' . self::KEY_FILE);
        $left = [];
        if (!$gone) {
            $left[] = basename((string) $this->self);
        }
        if (!$keyGone) {
            $left[] = self::KEY_FILE;
        }

        return [200, $this->page('ThreadCare ' . self::e($version) . ' is installed', $checked
            . ($left === [] ? '<p class="ok">The installer removed itself and its key file.</p>' : '<p class="bad">Remove these files from this directory yourself: <code>' . self::e(implode('</code>, <code>', $left)) . '</code></p>')
            . '<ol><li><a href="' . self::e($url) . '">Open ThreadCare</a>. The first visit asks for the key in <code>' . self::e($home) . '/data/setup-key.php</code> (read it by FTP or with the file manager) and for a password.</li>'
            . '<li>Let a cron job call the address on the page <em>System</em>, part <em>Cron</em>, or run <code>php ' . self::e($home) . '/bin/threadcare cron</code> every ten minutes.</li>'
            . '<li>Later versions are put in from the page <em>System</em>.</li></ol>')];
    }

    private function checkPage(string $key, string $home): string
    {
        $checks = Preflight::run(Preflight::facts($home, $home . '/data'), $home, $home . '/data');
        $rows = '';
        foreach ($checks as $check) {
            $class = $check->status === Check::OK ? 'ok' : ($check->status === Check::WARNING ? 'warn' : 'bad');
            $rows .= '<tr class="' . $class . '"><td>' . self::e($check->name) . '</td><td>' . self::e($check->found) . ($check->advice === '' ? '' : '<br><small>' . self::e($check->advice) . '</small>') . '</td></tr>';
        }
        $ready = Preflight::ready($checks);
        $notice = $this->inside($home)
            ? '<p class="warn">This home lies inside the document root. The installer closes it with an <code>.htaccess</code> file, which only Apache obeys. If you can, choose a directory <em>next to</em> this one.</p>'
            : '';
        $form = '<form method="post"><input type="hidden" name="key" value="' . self::e($key) . '"><input type="hidden" name="step" value="check">'
            . '<p><label>Home of ThreadCare (releases, data and the command line go here)<br><input name="home" size="60" value="' . self::e($home) . '"></label> <button>Check this</button></p></form>';
        $go = $ready
            ? $this->form($key, $home, 'install', 'Install ThreadCare ' . $this->manifest->version)
            : '<p class="bad">This host cannot run ThreadCare yet. Fix what is marked and check again.</p>';

        return $this->page('What this host allows', '<table>' . $rows . '</table>' . $notice . $form . $go);
    }

    /** @param array<mixed> $server */
    private function keyPage(array $server, string $error = ''): string
    {
        $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
        $local = in_array($server['SERVER_NAME'] ?? '', ['localhost', '127.0.0.1', '::1'], true);

        return $this->page('Install ThreadCare ' . $this->manifest->version, ($error === '' ? '' : '<p class="bad">' . self::e($error) . '</p>')
            . '<p>Open the file <code>' . self::e(self::KEY_FILE) . '</code> in this directory (by FTP or with the file manager of the host) and type the key it holds. Only someone who can read the files of this host can do that.</p>'
            . ($https || $local ? '' : '<p class="warn">This connection is not encrypted: the key travels in the clear. Use HTTPS if you can.</p>')
            . '<form method="post"><p><label>Key<br><input name="key" size="40" autocomplete="off" autofocus></label> <button>Continue</button></p></form>');
    }

    private function form(string $key, string $home, string $step, string $label, bool $auto = false): string
    {
        return '<form method="post" id="next"><input type="hidden" name="key" value="' . self::e($key) . '"><input type="hidden" name="home" value="' . self::e($home) . '">'
            . '<input type="hidden" name="step" value="' . $step . '"><p><button>' . self::e($label) . '</button></p></form>'
            . ($auto ? '<script>document.getElementById("next").submit();</script>' : '');
    }

    private function page(string $title, string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>'
            . strip_tags($title) . ' · ThreadCare</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:46rem;margin:2rem auto;padding:0 1rem;color:#222}'
            . 'table{border-collapse:collapse;width:100%}td{padding:.35rem .5rem;border-bottom:1px solid #ddd;vertical-align:top}.ok td:first-child,p.ok{color:#176b2c}.warn td:first-child,p.warn{color:#8a5a00}'
            . '.bad td:first-child,p.bad{color:#a11}input{font:inherit;padding:.2rem .4rem}button{font:inherit;padding:.3rem .9rem}code{background:#f0f0f0;padding:0 .2rem}small{color:#555}</style></head><body><h1>'
            . $title . '</h1>' . $body . '</body></html>';
    }

    /** The key of this installer: made on the first call, kept in a file that only the first line keeps from being fetched. */
    private function key(): ?string
    {
        $file = $this->docroot . '/' . self::KEY_FILE;
        $text = @file_get_contents($file);
        if ($text === false) {
            $made = implode('-', str_split(bin2hex(random_bytes(10)), 5));
            if (@file_put_contents($file, "<?php http_response_code(404); exit; ?>\nThreadCare installer key: $made\n") === false) {
                return null;
            }
            @chmod($file, 0600);
            $text = "\nThreadCare installer key: $made\n";
        }

        return preg_match('/^ThreadCare installer key: (\S+)\s*$/m', $text, $m) === 1 ? $m[1] : null;
    }

    private function proposedHome(): string
    {
        $parent = dirname($this->docroot);

        return (is_writable($parent) ? $parent : $this->docroot) . '/threadcare-home';
    }

    private function inside(string $home): bool
    {
        $docroot = rtrim(str_replace('\\', '/', $this->docroot), '/');

        return $home === $docroot || str_starts_with($home, $docroot . '/');
    }

    private function closeHome(string $home): void
    {
        @file_put_contents($home . '/.htaccess', "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
        @file_put_contents($home . '/index.html', '');
    }

    /** @param array<mixed> $server */
    private function address(array $server): string
    {
        $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
        $base = rtrim(str_replace('\\', '/', dirname(is_string($server['SCRIPT_NAME'] ?? null) ? $server['SCRIPT_NAME'] : '/')), '/');
        $host = is_string($server['HTTP_HOST'] ?? null) ? $server['HTTP_HOST'] : 'localhost';

        return ($https ? 'https://' : 'http://') . $host . $base . '/';
    }

    /** @return array{version: string, next: int}|null */
    private function state(string $home): ?array
    {
        $data = json_decode((string) @file_get_contents($home . '/' . self::STATE), true);
        if (!is_array($data) || !is_string($data['version'] ?? null) || !is_int($data['next'] ?? null)) {
            return null;
        }

        return ['version' => $data['version'], 'next' => $data['next']];
    }

    /** @param array{version: string, next: int} $state */
    private function saveState(string $home, array $state): void
    {
        if (@file_put_contents($home . '/' . self::STATE, json_encode($state)) === false) {
            throw new PackageException("Cannot write in $home");
        }
    }

    /** Takes back what a failed installation made: the half-unpacked release and the state; the other files are written last. */
    private function discard(string $home): void
    {
        $this->removeTree($home . '/releases/' . $this->manifest->version . '.partial');
        @unlink($home . '/' . self::STATE);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($path);
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
