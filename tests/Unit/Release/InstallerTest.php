<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Release\Home;
use ThreadCare\Release\Installer;
use ThreadCare\Release\InstallerBuilder;
use ThreadCare\Release\ReleaseBuilder;

final class InstallerTest extends TestCase
{
    private static string $bytes;
    private static string $vendor;
    private string $dir;
    private string $docroot;
    private string $home;
    /** @var list<string> */
    private array $probed = [];

    public static function setUpBeforeClass(): void
    {
        self::$vendor = sys_get_temp_dir() . '/tc-installer-vendor-' . getmypid();
        mkdir(self::$vendor . '/composer', 0755, true);
        file_put_contents(self::$vendor . '/autoload.php', '<?php // autoload');
        self::$bytes = (new ReleaseBuilder(dirname(__DIR__, 3), self::$vendor, 1))->build('1.2.3')->bytes;
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$vendor);
    }

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-installer-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $this->docroot = $this->dir . '/docroot';
        $this->home = $this->dir . '/home';
        mkdir($this->docroot, 0755, true);
        $this->probed = [];
    }

    protected function tearDown(): void
    {
        self::remove($this->dir);
    }

    public function testItAsksForTheKeyAndMakesTheKeyFile(): void
    {
        [$status, $page] = $this->installer()->handle('GET', [], []);

        self::assertSame(200, $status);
        self::assertStringContainsString('type the key', $page);
        self::assertNotSame('', $this->key());
        self::assertStringStartsWith('<?php http_response_code(404); exit; ?>', (string) file_get_contents($this->docroot . '/threadcare-install-key.php'));
        self::assertStringNotContainsString($this->key(), $page, 'the key is never shown on a page');
    }

    public function testTheSameKeyStaysUntilTheInstallerIsGone(): void
    {
        $this->installer()->handle('GET', [], []);
        $first = $this->key();
        $this->installer()->handle('GET', [], []);

        self::assertSame($first, $this->key());
    }

    public function testAWrongOrMissingKeyDoesNothing(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);

        foreach (['', 'wrong', 'x'] as $given) {
            [$status, $page] = $installer->handle('POST', ['key' => $given, 'step' => 'install', 'home' => $this->home], []);
            self::assertSame(403, $status);
            self::assertStringContainsString('not the key', $page);
        }
        self::assertDirectoryDoesNotExist($this->home);
    }

    public function testWithTheKeyItShowsWhatTheHostAllowsAndOffersTheInstallation(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);

        [$status, $page] = $installer->handle('POST', ['key' => $this->key(), 'step' => 'check', 'home' => $this->home], []);

        self::assertSame(200, $status);
        self::assertStringContainsString('Extension zlib', $page);
        self::assertStringContainsString('Install ThreadCare 1.2.3', $page);
        self::assertDirectoryDoesNotExist($this->home, 'looking changes nothing');
    }

    public function testAHomeInsideTheDocumentRootIsClosedAndSaidSo(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot, self::$bytes, null, $this->server([$this->docroot => '/'], [$inside]));
        $installer->handle('GET', [], []);

        [, $page] = $installer->handle('POST', ['key' => $this->key(), 'step' => 'check', 'home' => $inside], []);
        $this->install($installer, $inside);

        self::assertStringContainsString('inside the document root', $page);
        self::assertStringContainsString('Require all denied', (string) file_get_contents($inside . '/.htaccess'));
        self::assertFileExists($inside . '/index.html');
    }

    public function testTheInstallationMakesTheLayoutInStepsAndRemovesItself(): void
    {
        $self = $this->dir . '/installer-file.php';
        file_put_contents($self, '<?php // the installer');
        $installer = new Installer($this->docroot, self::$bytes, $self, $this->probe('<h1>Set up ThreadCare</h1>'), 0.0);
        $installer->handle('GET', [], []);

        [$status, $page, $requests] = $this->install($installer, $this->home);

        self::assertSame(200, $status);
        self::assertStringContainsString('ThreadCare 1.2.3 is installed', $page);
        self::assertGreaterThan(50, $requests, 'with no time to spare it goes one file at a time and still gets there');
        self::assertSame('1.2.3', Home::active($this->home));
        self::assertFileExists($this->home . '/releases/1.2.3/release.json');
        self::assertDirectoryDoesNotExist($this->home . '/releases/1.2.3.partial');
        self::assertFileDoesNotExist($this->home . '/install-state.json');
        self::assertTrue(is_dir($this->home . '/data') && is_dir($this->home . '/updates'));
        self::assertTrue(is_executable($this->home . '/bin/threadcare'));
        self::assertSame(['.htaccess', 'index.php'], array_values(array_diff(scandir($this->docroot) ?: [], ['.', '..'])), 'the installer and its key are gone');
        self::assertFileDoesNotExist($self);
        self::assertStringContainsString("\$home = '" . $this->home . "';", (string) file_get_contents($this->docroot . '/index.php'));
        self::assertStringContainsString('removed itself', $page);
        self::assertStringContainsString('answers with the setup page', $page);
    }

    public function testTheUnpackedReleaseIsWhatTheManifestSays(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);
        $this->install($installer, $this->home);

        $manifest = json_decode((string) file_get_contents($this->home . '/releases/1.2.3/release.json'), true);
        self::assertIsArray($manifest);
        foreach (array_slice($manifest['files'], 0, 200) as $name => $file) {
            self::assertSame($file['sha256'], hash_file('sha256', $this->home . '/releases/1.2.3/' . $name), $name);
        }
    }

    public function testTheRewriteKnowsTheDirectoryItLivesIn(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);
        $this->install($installer, $this->home, ['SCRIPT_NAME' => '/tools/threadcare-install.php', 'HTTP_HOST' => 'example.test']);

        self::assertMatchesRegularExpression('/RewriteEngine On\s+RewriteBase \/tools\//', (string) file_get_contents($this->docroot . '/.htaccess'));
        self::assertSame(['http://example.test/tools/'], $this->probed);
    }

    public function testWithoutASubdirectoryThereIsNoRewriteBase(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);
        $this->install($installer, $this->home);

        self::assertStringNotContainsString('RewriteBase', (string) file_get_contents($this->docroot . '/.htaccess'));
    }

    public function testAnAddressThatCannotBeAskedIsSaidNotFailed(): void
    {
        $installer = new Installer($this->docroot, self::$bytes, null, static fn (string $u): ?string => null);
        $installer->handle('GET', [], []);

        [, $page] = $this->install($installer, $this->home);

        self::assertStringContainsString('is installed', $page);
        self::assertStringContainsString('could not ask its own address', $page);
    }

    public function testAnAddressThatAnswersWithSomethingElseIsReported(): void
    {
        $installer = new Installer($this->docroot, self::$bytes, null, static fn (string $u): string => '<h1>Welcome to nginx</h1>');
        $installer->handle('GET', [], []);

        [, $page] = $this->install($installer, $this->home);

        self::assertStringContainsString('not with the setup page', $page);
    }

    public function testADocumentRootThatHoldsSomethingElseIsLeftAlone(): void
    {
        file_put_contents($this->docroot . '/index.php', '<?php echo "a blog";');
        $installer = $this->installer();
        $installer->handle('GET', [], []);

        [$status, $page] = $this->install($installer, $this->home);

        self::assertSame(500, $status);
        self::assertStringContainsString('already has a index.php', $page);
        self::assertSame('<?php echo "a blog";', file_get_contents($this->docroot . '/index.php'));
        self::assertDirectoryDoesNotExist($this->home);
    }

    public function testAnInstallationIsNotMadeOverAnotherOne(): void
    {
        $installer = $this->installer();
        $installer->handle('GET', [], []);
        $this->install($installer, $this->home);
        $other = $this->dir . '/second-docroot';
        mkdir($other);
        $second = new Installer($other, self::$bytes, null, $this->probe('x'));
        $second->handle('GET', [], []);

        [$status, $page] = $second->handle('POST', ['key' => (string) $this->keyIn($other), 'step' => 'install', 'home' => $this->home], []);

        self::assertSame(500, $status);
        self::assertStringContainsString('is installed in', $page);
        self::assertSame('1.2.3', Home::active($this->home));
    }

    public function testADamagedPackageIsNotUnpacked(): void
    {
        $bytes = self::$bytes;
        $at = (int) strpos($bytes, 'TERMS AND CONDITIONS'); // the licence is stored or packed; damage the packed bytes of any file
        $bytes = substr_replace($bytes, 'XX', 100 + $at, 2);
        $installer = new Installer($this->docroot, $bytes, null, $this->probe('x'));
        $installer->handle('GET', [], []);

        [$status, $page] = $this->install($installer, $this->home);

        self::assertSame(500, $status);
        self::assertStringContainsString('The installation stopped', $page);
        self::assertNull(Home::active($this->home));
        self::assertFileDoesNotExist($this->docroot . '/index.php');
    }

    public function testTheProgramOfTheInstallerIsTheSameForEveryVersion(): void
    {
        $builder = new InstallerBuilder(dirname(__DIR__, 3));

        self::assertSame($builder->phpPart(), $builder->phpPart());
        self::assertStringEndsWith('__halt_compiler();', $builder->phpPart());
        self::assertStringNotContainsString('1.2.3', $builder->phpPart());
    }

    public function testTheInstallerFileIsPhpWithAZipBehindIt(): void
    {
        $installer = (new InstallerBuilder(dirname(__DIR__, 3)))->build(new ReleaseBuilder(dirname(__DIR__, 3), self::$vendor, 1), '1.2.3');
        $file = $this->dir . '/threadcare-install.php';
        file_put_contents($file, $installer);

        exec('php -l ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        $zip = \ThreadCare\Release\ZipReader::open($file);
        self::assertNotNull($zip->find('release.json'));
        self::assertSame([], \ThreadCare\Release\Manifest::of($zip)->problems($zip));
    }

    public function testAHomeThatTheWebServerHandsOutIsRefused(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot, self::$bytes, null, $this->server([$this->docroot => '/']));
        [$status, $page] = $this->install($installer, $inside);

        self::assertSame(500, $status);
        self::assertStringContainsString('hands out the files', $page);
        self::assertNull(Home::active($inside));
        self::assertFileDoesNotExist($this->docroot . '/index.php');
        self::assertSame([], glob($inside . '/data/*'), 'the test file is gone again');
    }

    public function testBeingToldThatItIsClosedDoesNotOverruleWhatTheInstallerSees(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot, self::$bytes, null, $this->server([$this->docroot => '/']));
        $installer->handle('GET', [], []);
        [$status, $page] = $installer->handle('POST', ['key' => $this->key(), 'step' => 'install', 'home' => $inside, 'closed' => '1'], []);

        self::assertSame(500, $status);
        self::assertStringContainsString('hands out the files', $page);
    }

    public function testAClosedHomeInsideTheDocumentRootIsUsed(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot, self::$bytes, null, $this->server([$this->docroot => '/'], [$inside]));
        [$status, $page] = $this->install($installer, $inside);

        self::assertSame(200, $status);
        self::assertStringContainsString('is installed', $page);
        self::assertSame([], glob($inside . '/data/probe-*'));
        self::assertSame([], glob($this->docroot . '/threadcare-probe-*'));
    }

    public function testAHostThatDoesNotReachItselfAsksThePersonFirst(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot, self::$bytes, null, static fn (string $url): ?string => null);
        [$status, $page] = $this->install($installer, $inside);

        self::assertSame(200, $status);
        self::assertStringContainsString('One thing to look at first', $page);
        self::assertStringContainsString('http://localhost/threadcare-home/data/probe-', $page);
        self::assertDirectoryDoesNotExist($inside . '/releases');
        self::assertCount(1, glob($inside . '/data/probe-*.json') ?: [], 'the file the person is asked to open is there');

        [$status, $page] = $installer->handle('POST', ['key' => $this->key(), 'step' => 'install', 'home' => $inside, 'closed' => '1'], []);
        for ($i = 0; str_contains($page, 'value="continue"') && $i < 1000; $i++) {
            [$status, $page] = $installer->handle('POST', ['key' => $this->key(), 'step' => 'continue', 'home' => $inside], []);
        }
        self::assertSame(200, $status);
        self::assertSame('1.2.3', Home::active($inside));
        self::assertSame([], glob($inside . '/data/probe-*'));
    }

    public function testNoAnswerForTheTestFileIsNotTakenForClosed(): void
    {
        $inside = $this->docroot . '/threadcare-home';
        $server = $this->server([$this->docroot => '/']);
        $installer = new Installer($this->docroot, self::$bytes, null, static fn (string $url): ?string => str_contains($url, '/data/') ? null : $server($url));
        [, $page] = $this->install($installer, $inside);

        self::assertStringContainsString('One thing to look at first', $page);
    }

    public function testAHomeInTheServersDocumentRootAboveTheInstallerIsProvedToo(): void
    {
        mkdir($this->docroot . '/tools');
        $home = $this->docroot . '/threadcare-home';
        $installer = new Installer($this->docroot . '/tools', self::$bytes, null, $this->server([$this->docroot => '/']));
        $installer->handle('GET', [], []);
        preg_match('/key: (\S+)/', (string) file_get_contents($this->docroot . '/tools/' . Installer::KEY_FILE), $m);
        [$status, $page] = $installer->handle('POST', ['key' => $m[1] ?? '', 'step' => 'install', 'home' => $home], ['DOCUMENT_ROOT' => $this->docroot, 'SCRIPT_NAME' => '/tools/threadcare-install.php']);

        self::assertSame(500, $status);
        self::assertStringContainsString('http://localhost/threadcare-home/data/probe-', $page);
    }

    public function testTheProposedHomeIsOutsideOfTheServersDocumentRoot(): void
    {
        mkdir($this->docroot . '/tools');
        $installer = new Installer($this->docroot . '/tools', self::$bytes, null, $this->probe(''));
        $installer->handle('GET', [], []);
        preg_match('/key: (\S+)/', (string) file_get_contents($this->docroot . '/tools/' . Installer::KEY_FILE), $m);
        [, $page] = $installer->handle('POST', ['key' => $m[1] ?? ''], ['DOCUMENT_ROOT' => $this->docroot, 'SCRIPT_NAME' => '/tools/threadcare-install.php']);

        self::assertStringContainsString('value="' . str_replace('\\', '/', (string) realpath($this->dir)) . '/threadcare-home"', $page);
    }

    public function testAHomeThatIsNotAFullPathIsRefused(): void
    {
        foreach (['threadcare-home', $this->docroot . '/../docroot/threadcare-home'] as $given) {
            [$status, $page] = $this->install($this->installer(), $given);

            self::assertSame(500, $status, $given);
            self::assertStringContainsString('full path', $page, $given);
        }
    }

    public function testTheReleaseDoesNotOpenItsOwnPublicDirectory(): void
    {
        $this->install($this->installer(), $this->home);
        $release = Home::releasePath($this->home, '1.2.3');

        self::assertFileDoesNotExist($release . '/public/.htaccess');
        self::assertFileExists($release . '/stub/htaccess');
        self::assertStringContainsString('Require all denied', (string) file_get_contents($release . '/.htaccess'));
        self::assertStringContainsString('RewriteRule', (string) file_get_contents($this->docroot . '/.htaccess'));
    }

    /**
     * A web server as the probe sees it: files under the given directories by their address, except below the closed ones.
     *
     * @param array<string, string> $roots directory => path of its address
     * @param list<string> $closed
     * @return callable(string): ?string
     */
    private function server(array $roots, array $closed = []): callable
    {
        return static function (string $url) use ($roots, $closed): ?string {
            $path = (string) parse_url($url, PHP_URL_PATH);
            foreach ($roots as $directory => $base) {
                if ($path === $base) {
                    return '<h1>Set up ThreadCare</h1>';
                }
                if (str_starts_with($path, $base)) {
                    $file = $directory . '/' . substr($path, strlen($base));
                    foreach ($closed as $not) {
                        if (str_starts_with($file, $not . '/')) {
                            return 'Forbidden';
                        }
                    }

                    return is_file($file) ? (string) file_get_contents($file) : 'Not Found';
                }
            }

            return null;
        };
    }

    private function installer(): Installer
    {
        return new Installer($this->docroot, self::$bytes, null, $this->probe('<h1>Set up ThreadCare</h1>'));
    }

    /** @return callable(string): ?string */
    private function probe(string $answer): callable
    {
        return function (string $url) use ($answer): string {
            $this->probed[] = $url;

            return $answer;
        };
    }

    private function key(): string
    {
        return (string) $this->keyIn($this->docroot);
    }

    private function keyIn(string $docroot): ?string
    {
        return preg_match('/key: (\S+)/', (string) @file_get_contents($docroot . '/threadcare-install-key.php'), $m) === 1 ? $m[1] : null;
    }

    /**
     * Follows the pages of an installation to the end.
     *
     * @param array<string, string> $server
     * @return array{int, string, int} the status and the last page, and the number of requests
     */
    private function install(Installer $installer, string $home, array $server = []): array
    {
        $installer->handle('GET', [], []);
        $key = $this->keyIn($this->docroot) ?? '';
        [$status, $page] = $installer->handle('POST', ['key' => $key, 'step' => 'install', 'home' => $home], $server);
        $requests = 1;
        while (str_contains($page, 'value="continue"') && $requests < 1000) {
            [$status, $page] = $installer->handle('POST', ['key' => $key, 'step' => 'continue', 'home' => $home], $server);
            $requests++;
        }

        return [$status, $page, $requests];
    }

    private static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($path);
    }
}
