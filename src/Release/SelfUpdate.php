<?php

declare(strict_types=1);

namespace ThreadCare\Release;

use Closure;
use ThreadCare\Core\Version;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\RunStore;
use Throwable;

/**
 * Puts another release into a home (docs/PHASE4.md 2.5): prepare() verifies a package and takes a copy of it, step() unpacks it a
 * piece at a time, apply() switches to it and asks whether it answers. rollback() switches back to the release that was kept.
 * Nothing of a package runs before apply() has rewritten the pointer.
 */
final class SelfUpdate
{
    public const string LOG = 'update-log.json';
    public const string BACKUPS = 'update-backup';
    private const string STATE = 'state.json';
    private const string COPY = '.package.zip';
    /** What of data/ is not copied before a switch and not put back after a failed one. */
    // the vulnerabilities are read again at any time, and a release reads what another one wrote of them
    private const array NOT_COPIED = ['sessions', 'runs', 'vulnerabilities', self::BACKUPS, self::LOG, 'update-health.json', 'auth.log'];

    private readonly string $updates;

    /**
     * @param Closure(string): bool $answers whether ThreadCare now answers as the given version
     * @param float $budget seconds one step() may unpack for
     */
    public function __construct(
        private readonly string $home,
        private readonly string $data,
        private readonly Closure $answers,
        private readonly float $budget = 2.5,
        private readonly string $current = Version::CURRENT,
    ) {
        $this->updates = $home . '/updates';
    }

    /** @return list<string> the names of the archives that were put into `<home>/updates/` */
    public function packages(): array
    {
        $names = array_map('basename', glob($this->updates . '/*.zip') ?: []);
        sort($names);

        return $names;
    }

    /**
     * The update that was begun, or null.
     *
     * @return array{version: string, sha256: string, next: int, total: int, kept: bool}|null
     */
    public function pending(): ?array
    {
        $state = json_decode((string) @file_get_contents($this->updates . '/' . self::STATE), true);
        if (!is_array($state) || !is_string($state['version'] ?? null) || !Manifest::isVersion($state['version'])
            || !is_string($state['sha256'] ?? null) || !is_int($state['next'] ?? null) || !is_int($state['total'] ?? null)) {
            return null;
        }

        return ['version' => $state['version'], 'sha256' => $state['sha256'], 'next' => $state['next'], 'total' => $state['total'], 'kept' => ($state['kept'] ?? false) === true];
    }

    /** Verifies the package and keeps a copy of it for the steps. Returns its version. */
    public function prepare(string $file, string $sha256, bool $downgrade = false): string
    {
        $sha256 = strtolower(trim($sha256));
        if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new PackageException('The SHA-256 is 64 characters, 0 to 9 and a to f. Copy it from the page of the release.');
        }
        if (!is_dir($this->updates) && !@mkdir($this->updates, 0755, true)) {
            throw new PackageException("Cannot make $this->updates");
        }
        return $this->alone(function () use ($file, $sha256, $downgrade): string {
            $this->discard();
            $copy = $this->updates . '/' . self::COPY;
            // verified and unpacked from the same copy, so that the file cannot be exchanged in between
            if (!@copy($file, $copy)) {
                throw new PackageException('The package cannot be read.');
            }
            try {
                if (!hash_equals($sha256, (string) hash_file('sha256', $copy))) {
                    throw new PackageException('The file does not have this SHA-256. Either the sum is of another file or the file is not the release; nothing was changed.');
                }
                $zip = ZipReader::open($copy);
                $manifest = Manifest::of($zip);
                $problems = $manifest->problems($zip);
                if ($problems !== []) {
                    throw new PackageException('The package is not what its manifest says (' . implode(', ', array_slice($problems, 0, 3)) . ').');
                }
                if ($manifest->version === $this->current) {
                    throw new PackageException("ThreadCare $this->current is what runs already.");
                }
                if (version_compare($manifest->version, $this->current, '<') && !$downgrade) {
                    throw new PackageException("The package is ThreadCare $manifest->version, which is older than $this->current. Confirm that you want to go back.");
                }
                if ($manifest->dataFormat < $this->dataFormat()) {
                    throw new PackageException("ThreadCare $manifest->version knows the data format $manifest->dataFormat, and your data is of format {$this->dataFormat()}. It could not read it.");
                }
                $this->requirements($zip);
                $this->save($manifest->version, $sha256, 0, count($zip->files()), is_dir(Home::releasePath($this->home, $manifest->version)));

                return $manifest->version;
            } catch (Throwable $e) {
                @unlink($copy);

                throw $e;
            }
        });
    }

    /** Unpacks as much as the budget allows, at least one file. True when everything is in place. */
    public function step(): bool
    {
        return $this->alone(function (): bool {
            $state = $this->pending() ?? throw new PackageException('No update was begun.');
            if ($state['next'] >= $state['total']) {
                return true;
            }
            $zip = ZipReader::open($this->updates . '/' . self::COPY);
            $names = array_keys($zip->files());
            sort($names, SORT_STRING);
            $partial = Home::releasePath($this->home, $state['version']) . '.partial';
            if ($state['next'] === 0) {
                self::removeTree($partial);
            }
            $started = microtime(true);
            $next = $state['next'];
            while ($next < count($names) && ($next === $state['next'] || microtime(true) - $started < $this->budget)) {
                $name = $names[$next];
                $entry = $zip->find($name);
                if ($entry === null || !ZipReader::isSafeName($name)) {
                    throw new PackageException("The package holds a path that is not allowed: $name");
                }
                $target = $partial . '/' . $name;
                is_dir(dirname($target)) || @mkdir(dirname($target), 0755, true);
                if (@file_put_contents($target, $zip->contents($entry)) === false) {
                    throw new PackageException("Cannot write $target");
                }
                @chmod($target, $entry->mode);
                $next++;
            }
            if ($next === count($names)) {
                $release = Home::releasePath($this->home, $state['version']);
                if (Home::active($this->home) === $state['version']) {
                    throw new PackageException("ThreadCare {$state['version']} is what runs already.");
                }
                self::removeTree($release);
                if (!@rename($partial, $release)) {
                    throw new PackageException("Cannot move the unpacked release into place: $release");
                }
            }
            $this->save($state['version'], $state['sha256'], $next, $state['total'], $state['kept']);

            return $next === count($names);
        });
    }

    /** Forgets an update that was begun. */
    public function cancel(): void
    {
        $this->alone(function (): bool {
            $this->discard();

            return true;
        });
    }

    /** Switches to the unpacked release. Returns its version. */
    public function apply(bool $check = true): string
    {
        return $this->alone(function () use ($check): string {
            $state = $this->pending();
            if ($state === null || $state['next'] < $state['total']) {
                throw new PackageException('There is no unpacked update to switch to.');
            }
            $from = Home::active($this->home) ?? throw new PackageException('This home has no active release.');
            $this->switch($from, $state['version'], $check);
            @unlink($this->updates . '/' . self::STATE);
            @unlink($this->updates . '/' . self::COPY);
            // two releases are kept: the one that runs and the one before it
            foreach ($this->releases() as $version) {
                if ($version !== $from && $version !== $state['version']) {
                    self::removeTree(Home::releasePath($this->home, $version));
                }
            }

            return $state['version'];
        });
    }

    /** The release one can go back to: the other one that lies in the home, if it can read the data. */
    public function previous(): ?string
    {
        $active = Home::active($this->home);
        $others = array_values(array_filter($this->releases(), static fn (string $v): bool => $v !== $active));
        if (count($others) !== 1 || $this->pending() !== null) {
            return null;
        }
        $manifest = json_decode((string) @file_get_contents(Home::releasePath($this->home, $others[0]) . '/' . Manifest::FILE), true);

        return is_array($manifest) && is_int($manifest['dataFormat'] ?? null) && $manifest['dataFormat'] >= $this->dataFormat() ? $others[0] : null;
    }

    /** Switches back to {@see previous()}. Returns its version. */
    public function rollback(bool $check = true): string
    {
        return $this->alone(function () use ($check): string {
            $to = $this->previous() ?? throw new PackageException('There is no release to go back to that can read the data.');
            $this->switch(Home::active($this->home) ?? throw new PackageException('This home has no active release.'), $to, $check);

            return $to;
        });
    }

    private function switch(string $from, string $to, bool $check): void
    {
        $cron = fopen($this->data . '/cron.lock', 'c');
        if ($cron === false || !flock($cron, LOCK_EX | LOCK_NB)) {
            throw new PackageException('The cron address is at work just now. Try again in a minute.');
        }
        try {
            $runs = new RunStore($this->data);
            // the sites there are: what a removed one left behind holds nothing up
            foreach ((new SiteStore($this->data))->all() as $site) {
                if ($runs->running($site->id) !== null) {
                    throw new PackageException('An update of a site is going on. ThreadCare is not replaced under it; try again when it has ended.');
                }
            }
            $backup = $this->data . '/' . self::BACKUPS . '/' . $from . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
            if (!@mkdir($backup, 0700, true)) {
                throw new PackageException("Cannot make $backup");
            }
            foreach (array_diff(scandir($this->data) ?: [], ['.', '..'], self::NOT_COPIED) as $name) {
                if (!str_ends_with($name, '.lock')) {
                    self::copyTree($this->data . '/' . $name, $backup . '/' . $name);
                }
            }
            Home::activate($this->home, $to);
            if ($check && !($this->answers)($to)) {
                Home::activate($this->home, $from);
                foreach (array_diff(scandir($backup) ?: [], ['.', '..']) as $name) {
                    self::copyTree($backup . '/' . $name, $this->data . '/' . $name);
                }
                $this->log($from, $to, 'rolled back: the new version did not answer');

                throw new PackageException("ThreadCare $to did not answer, so $from is back and your data is as it was. The log of the web server may say why. If this host cannot reach its own address, tick the box that skips the check.");
            }
            $this->log($from, $to, $check ? 'done' : 'done, not checked');
            $this->prune($backup);
        } finally {
            fclose($cron);
        }
    }

    /**
     * Of the copies of the data taken before a switch, the two newest stay, as two releases do: each holds the secrets of
     * the sites, also of those removed since.
     */
    private function prune(string $newest): void
    {
        $all = $this->data . '/' . self::BACKUPS;
        $older = [];
        foreach (array_diff(scandir($all) ?: [], ['.', '..']) as $name) {
            if ("$all/$name" !== $newest && preg_match('/-(\d{8}-\d{6})-[0-9a-f]{4}$/D', $name, $taken) === 1) {
                $older["$all/$name"] = $taken[1];
            }
        }
        arsort($older, SORT_STRING);
        foreach (array_slice(array_keys($older), 1) as $old) {
            self::removeTree($old);
        }
    }

    /** What the new release asks of PHP, read from its composer.json: nothing of it is run to find out. */
    private function requirements(ZipReader $zip): void
    {
        $entry = $zip->find('composer.json');
        $json = $entry === null ? null : json_decode($zip->contents($entry), true);
        $require = is_array($json) && is_array($json['require'] ?? null) ? $json['require'] : [];
        foreach ($require as $name => $constraint) {
            $name = (string) $name;
            if ($name === 'php' && is_string($constraint) && preg_match('/\d+\.\d+(\.\d+)?/', $constraint, $m) === 1 && version_compare(PHP_VERSION, $m[0], '<')) {
                throw new PackageException("This release needs PHP $m[0], and this host runs " . PHP_VERSION . '.');
            }
            if (str_starts_with($name, 'ext-') && !extension_loaded(substr($name, 4))) {
                throw new PackageException('This release needs the PHP extension ' . substr($name, 4) . ', which this host does not have.');
            }
        }
    }

    private function dataFormat(): int
    {
        $stored = json_decode((string) @file_get_contents($this->data . '/' . DataVersion::FILE), true);

        return is_array($stored) && is_int($stored['dataFormat'] ?? null) ? $stored['dataFormat'] : 1;
    }

    /** @return list<string> the versions that lie in releases/ */
    private function releases(): array
    {
        $versions = array_map('basename', glob($this->home . '/releases/*', GLOB_ONLYDIR) ?: []);

        return array_values(array_filter($versions, static fn (string $v): bool => Manifest::isVersion($v) && !str_ends_with($v, '.partial')));
    }

    /** @param bool $kept whether there was a release of this version already when the update was begun */
    private function save(string $version, string $sha256, int $next, int $total, bool $kept): void
    {
        $json = json_encode(['version' => $version, 'sha256' => $sha256, 'next' => $next, 'total' => $total, 'kept' => $kept], JSON_THROW_ON_ERROR);
        if (@file_put_contents($this->updates . '/' . self::STATE, $json) !== strlen($json)) {
            throw new PackageException("Cannot write in $this->updates");
        }
    }

    private function discard(): void
    {
        $state = $this->pending();
        if ($state !== null && Home::active($this->home) !== $state['version']) {
            self::removeTree(Home::releasePath($this->home, $state['version']) . '.partial');
            // a release that was there before, the way back when this is a step back, is not this update's to take away
            if (!$state['kept']) {
                self::removeTree(Home::releasePath($this->home, $state['version']));
            }
        }
        @unlink($this->updates . '/' . self::STATE);
        @unlink($this->updates . '/' . self::COPY);
    }

    private function log(string $from, string $to, string $result): void
    {
        $file = $this->data . '/' . self::LOG;
        $log = json_decode((string) @file_get_contents($file), true);
        $log = is_array($log) ? array_slice(array_values($log), -49) : [];
        $log[] = ['time' => gmdate('Y-m-d\TH:i:s\Z'), 'from' => $from, 'to' => $to, 'result' => $result];
        @file_put_contents($file, json_encode($log, JSON_PRETTY_PRINT));
        @chmod($file, 0600);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function alone(callable $work): mixed
    {
        is_dir($this->updates) || @mkdir($this->updates, 0755, true);
        $lock = @fopen($this->updates . '/lock', 'c');
        if ($lock === false) {
            throw new PackageException("Cannot write in $this->updates");
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new PackageException('Another request is working on an update just now. Try again in a moment.');
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        if (is_link($from)) {
            return;
        }
        if (is_file($from)) {
            if (!@copy($from, $to) || !@chmod($to, 0600)) {
                throw new PackageException("Cannot copy $from");
            }

            return;
        }
        if (!is_dir($to) && !@mkdir($to, 0700, true)) {
            throw new PackageException("Cannot make $to");
        }
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $name) {
            self::copyTree("$from/$name", "$to/$name");
        }
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($path);
    }
}
