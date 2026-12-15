<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Release\Home;
use ThreadCare\Release\PackageException;

final class HomeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-home-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/bin', 0755, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testThePointerNamesTheActiveReleaseAndIsReplacedByRename(): void
    {
        self::assertNull(Home::active($this->dir));

        Home::activate($this->dir, '0.1.0');
        self::assertSame('0.1.0', Home::active($this->dir));

        chmod($this->dir . '/current.php', 0444);
        Home::activate($this->dir, '0.2.0-rc.1');
        self::assertSame('0.2.0-rc.1', Home::active($this->dir));
        self::assertSame([], glob($this->dir . '/*.tmp'), 'no temporary file is left');
    }

    public function testThePointerEndsTheScriptWhenFetchedAsAPage(): void
    {
        Home::activate($this->dir, '0.1.0');
        exec('php ' . escapeshellarg($this->dir . '/current.php') . ' 2>&1', $out, $code);

        self::assertSame('', implode('', $out), 'nothing of the pointer is shown');
    }

    public function testAPointerThatIsNotOneNamesNothing(): void
    {
        foreach (['', "no newline", "<?php exit; ?>\nnot json", "<?php exit; ?>\n{\"release\":\"../../etc\"}", "<?php exit; ?>\n{\"release\":1}", "<?php exit; ?>\n[]"] as $text) {
            file_put_contents($this->dir . '/current.php', $text);
            self::assertNull(Home::active($this->dir), $text);
        }
    }

    public function testOnlyAVersionNamesAReleaseDirectory(): void
    {
        self::assertSame($this->dir . '/releases/1.2.3', Home::releasePath($this->dir, '1.2.3'));

        $this->expectException(PackageException::class);
        Home::releasePath($this->dir, '../x');
    }

    public function testThePointerRefusesWhatIsNoVersion(): void
    {
        $this->expectException(PackageException::class);
        Home::activate($this->dir, 'latest');
    }

    public function testTheStubGetsTheHomeAndIsStillPhp(): void
    {
        $template = (string) file_get_contents(dirname(__DIR__, 3) . '/stub/index.php');
        $stub = Home::stub($template, "/srv/it's here");

        self::assertStringContainsString("\$home = '/srv/it\\'s here';", $stub);
        self::assertStringNotContainsString('@HOME@', $stub);
        file_put_contents($this->dir . '/stub.php', $stub);
        exec('php -l ' . escapeshellarg($this->dir . '/stub.php') . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testAStubWithoutAPlaceForTheHomeIsRefused(): void
    {
        $this->expectException(PackageException::class);
        Home::stub('<?php echo 1;', '/x');
    }

    public function testTheLauncherStartsTheActiveReleaseWithItsHome(): void
    {
        copy(dirname(__DIR__, 3) . '/stub/threadcare', $this->dir . '/bin/threadcare');
        foreach (['1.0.0', '1.1.0'] as $release) {
            mkdir($this->dir . "/releases/$release/bin", 0755, true);
            file_put_contents($this->dir . "/releases/$release/bin/threadcare", "#!/usr/bin/env php\n<?php echo \"release $release in \", THREADCARE_HOME, \"\\n\";\n");
        }

        Home::activate($this->dir, '1.0.0');
        self::assertSame("release 1.0.0 in $this->dir", $this->launch());
        Home::activate($this->dir, '1.1.0');
        self::assertSame("release 1.1.0 in $this->dir", $this->launch());
    }

    public function testTheLauncherSaysWhenThereIsNoReleaseToStart(): void
    {
        copy(dirname(__DIR__, 3) . '/stub/threadcare', $this->dir . '/bin/threadcare');
        exec('php ' . escapeshellarg($this->dir . '/bin/threadcare') . ' 2>&1', $out, $code);

        self::assertSame(1, $code);
        self::assertStringContainsString('no release to start', implode("\n", $out));
    }

    public function testWithoutAHomeTheProgramRunsFromItsCheckout(): void
    {
        self::assertFalse(Home::isInstalled());
        self::assertSame('/checkout', Home::base('/checkout'));
        self::assertSame('/checkout/bin/threadcare', Home::command('/checkout'));
    }

    private function launch(): string
    {
        exec('php ' . escapeshellarg($this->dir . '/bin/threadcare') . ' 2>&1', $out);

        return implode("\n", $out);
    }
}
