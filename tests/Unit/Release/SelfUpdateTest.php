<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ThreadCare\Release\HealthCheck;
use ThreadCare\Release\Home;
use ThreadCare\Release\Manifest;
use ThreadCare\Release\Migrations;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\SelfUpdate;
use ThreadCare\Release\ZipWriter;
use ThreadCare\Schedule\Cron;
use ThreadCare\Updating\RunStore;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;

final class SelfUpdateTest extends TestCase
{
    private string $home;
    private string $data;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/tc-self-update-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->data = $this->home . '/data';
        mkdir($this->data, 0700, true);
        $this->release('1.0.0');
        Home::activate($this->home, '1.0.0');
        file_put_contents($this->data . '/version.json', '{"dataFormat":1,"program":"1.0.0"}');
        mkdir($this->data . '/sites');
        file_put_contents($this->data . '/sites/one.json', 'as it was');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    public function testARightPackageReplacesTheVersionKeepsTheDataAndLeavesThePreviousRelease(): void
    {
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        self::assertSame('1.1.0', $update->prepare($file, $sum));
        self::assertSame('1.0.0', Home::active($this->home));
        $this->unpack($update);
        self::assertSame('1.1.0', $update->apply());

        self::assertSame('1.1.0', Home::active($this->home));
        self::assertSame('as it was', file_get_contents($this->data . '/sites/one.json'));
        self::assertDirectoryExists($this->home . '/releases/1.0.0');
        self::assertNull($update->pending());
        self::assertSame('1.0.0', $update->previous());
        self::assertStringContainsString('"result": "done"', (string) file_get_contents($this->data . '/update-log.json'));
    }

    public function testItUnpacksInSteps(): void
    {
        $update = $this->update(budget: 0.0);
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);

        self::assertFalse($update->step());
        self::assertSame(1, $update->pending()['next'] ?? null);
        self::assertDirectoryDoesNotExist($this->home . '/releases/1.1.0');
        $this->unpack($update);
        self::assertFileExists($this->home . '/releases/1.1.0/public/index.php');
    }

    public function testOnlyTwoReleasesAreKept(): void
    {
        foreach (['1.1.0', '1.2.0'] as $version) {
            $update = $this->update();
            [$file, $sum] = $this->package($version);
            $update->prepare($file, $sum);
            $this->unpack($update);
            $update->apply();
        }

        self::assertDirectoryDoesNotExist($this->home . '/releases/1.0.0');
        self::assertDirectoryExists($this->home . '/releases/1.1.0');
    }

    public function testAWrongSumChangesNothing(): void
    {
        [$file] = $this->package('1.1.0');

        $this->refused(fn () => $this->update()->prepare($file, str_repeat('a', 64)), 'does not have this SHA-256');
    }

    public function testAPathThatLeavesTheReleaseIsRefused(): void
    {
        // the writer of packages refuses such a name, so it is written into the finished archive
        [$file] = $this->package('1.1.0', extra: ['xx/outside.php' => '<?php']);
        file_put_contents($file, str_replace('xx/outside.php', '../outside.php', (string) file_get_contents($file)));
        $sum = (string) hash_file('sha256', $file);

        try {
            $this->update()->prepare($file, $sum);
            self::fail('accepted');
        } catch (PackageException) {
            self::assertFileDoesNotExist($this->home . '/releases/outside.php');
            self::assertSame('1.0.0', Home::active($this->home));
        }
    }

    public function testADowngradeNeedsToBeConfirmed(): void
    {
        [$file, $sum] = $this->package('0.9.0');

        $this->refused(fn () => $this->update()->prepare($file, $sum), 'older');
        self::assertSame('0.9.0', $this->update()->prepare($file, $sum, true));
    }

    public function testTheVersionThatRunsIsRefused(): void
    {
        [$file, $sum] = $this->package('1.0.0');

        $this->refused(fn () => $this->update()->prepare($file, $sum), 'runs already');
    }

    public function testDataOfANewerFormatIsRefused(): void
    {
        file_put_contents($this->data . '/version.json', '{"dataFormat":2,"program":"1.0.0"}');
        [$file, $sum] = $this->package('1.1.0');

        $this->refused(fn () => $this->update()->prepare($file, $sum), 'data is of format 2');
    }

    public function testAReleaseThatNeedsAnotherPhpIsRefused(): void
    {
        [$file, $sum] = $this->package('1.1.0', composer: '{"require":{"php":">=99.0"}}');

        $this->refused(fn () => $this->update()->prepare($file, $sum), 'needs PHP 99.0');
    }

    public function testAVersionThatDoesNotAnswerIsRolledBackWithItsData(): void
    {
        $update = $this->update(function (): bool {
            file_put_contents($this->data . '/sites/one.json', 'damaged');

            return false;
        });
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);

        $this->refused(fn () => $update->apply(), 'did not answer');
        self::assertSame('as it was', file_get_contents($this->data . '/sites/one.json'));
        self::assertStringContainsString('rolled back', (string) file_get_contents($this->data . '/update-log.json'));
    }

    public function testWithoutTheCheckNothingIsAsked(): void
    {
        $update = $this->update(static fn (): bool => false);
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);

        self::assertSame('1.1.0', $update->apply(false));
    }

    public function testNotWhileARunOfASiteIsGoing(): void
    {
        (new SiteStore($this->data))->save(new Site('one', 'One', 'https://one.example/?threadcare=1', str_repeat('c', 64)));
        mkdir($this->data . '/runs/one', 0700, true);
        file_put_contents($this->data . '/runs/one/20261217-abc.json', json_encode(['id' => '20261217-abc', 'site' => 'one', 'state' => 'running', 'kind' => 'plugin', 'component' => 'x', 'created' => 1]));
        self::assertCount(1, (new RunStore($this->data))->of('one'));
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);

        $this->refused(fn () => $update->apply(), 'update of a site is going on');
    }

    public function testARunOfASiteThatIsGoneHoldsNothingUp(): void
    {
        mkdir($this->data . '/runs/gone', 0700, true);
        file_put_contents($this->data . '/runs/gone/20261217-abc.json', json_encode(['id' => '20261217-abc', 'site' => 'gone', 'state' => 'running', 'kind' => 'plugin', 'component' => 'x', 'created' => 1]));
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);

        self::assertSame('1.1.0', $update->apply());
    }

    public function testNotWhileTheCronIsAtWorkAndACronCallDuringTheSwitchLeaves(): void
    {
        $seen = null;
        $update = $this->update(function () use (&$seen): bool {
            $seen = (new Cron($this->data))->alone(static fn (): string => 'worked');

            return true;
        });
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);

        $lock = fopen($this->data . '/cron.lock', 'c');
        self::assertNotFalse($lock);
        flock($lock, LOCK_EX);
        $this->refused(fn () => $update->apply(), 'cron');
        fclose($lock);

        $update->apply();
        self::assertSame("busy\n", $seen);
    }

    public function testGoingBack(): void
    {
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);
        $update->apply();

        self::assertSame('1.0.0', $update->rollback());
        self::assertSame('1.0.0', Home::active($this->home));
    }

    public function testCancelRemovesWhatWasUnpacked(): void
    {
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);
        $update->cancel();

        self::assertNull($update->pending());
        self::assertDirectoryDoesNotExist($this->home . '/releases/1.1.0');
    }

    public function testMigrationsRunOnceInOrder(): void
    {
        $ran = [];
        $migrations = [
            2 => function () use (&$ran): void {
                $ran[] = 2;
            },
            3 => function () use (&$ran): void {
                $ran[] = 3;
            },
        ];
        Migrations::run($this->data, 3, $migrations, '2.0.0');
        Migrations::run($this->data, 3, $migrations, '2.0.0');

        self::assertSame([2, 3], $ran);
        self::assertSame(['dataFormat' => 3, 'program' => '2.0.0'], json_decode((string) file_get_contents($this->data . '/version.json'), true));
    }

    public function testAMigrationThatFailsLeavesTheFormatBeforeIt(): void
    {
        $migrations = [
            2 => static function (): void {
            },
            3 => static function (): void {
                throw new RuntimeException('no');
            },
        ];
        try {
            Migrations::run($this->data, 3, $migrations, '2.0.0');
            self::fail('no exception');
        } catch (RuntimeException) {
            self::assertSame(2, json_decode((string) file_get_contents($this->data . '/version.json'), true)['dataFormat']);
        }
    }

    public function testTheHealthTokenWorksOnlyWhileTheCheckWaits(): void
    {
        $token = null;
        $check = HealthCheck::web($this->data, 'http://example.test/', function (string $url) use (&$token): string {
            $token = substr($url, strpos($url, '=') + 1);
            self::assertTrue(HealthCheck::accepts($this->data, $token, time()));
            self::assertFalse(HealthCheck::accepts($this->data, 'another', time()));

            return "ThreadCare 1.1.0\n";
        });

        self::assertTrue($check('1.1.0'));
        self::assertFalse(HealthCheck::accepts($this->data, (string) $token, time()));
    }

    /** The release kept for the way back is not the package's to take away. */
    public function testCancellingAStepBackKeepsTheReleaseThatWasKept(): void
    {
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);
        $update->apply();
        self::assertSame('1.0.0', $this->update()->previous());
        [$file, $sum] = $this->package('1.0.0');

        // cancelled before anything was unpacked, halfway, and when all of it was
        foreach ([0, 1, 100] as $steps) {
            $update = $this->update(budget: 0.0);
            $update->prepare($file, $sum, true);
            for ($i = 0; $i < $steps && !$update->step(); $i++) {
            }
            $update->cancel();

            self::assertSame('1.0.0', $update->previous(), "cancelled after $steps steps");
            self::assertFileExists($this->home . '/releases/1.0.0/public/index.php');
            self::assertDirectoryDoesNotExist($this->home . '/releases/1.0.0.partial');
        }
    }

    /** Each copy holds the secrets of the sites, also of those removed since; what can be read again is not in it. */
    public function testOnlyTheTwoNewestCopiesOfTheDataAreKept(): void
    {
        mkdir($this->data . '/vulnerabilities');
        file_put_contents($this->data . '/vulnerabilities/source.jsonl', 'known');
        $update = $this->update();
        [$file, $sum] = $this->package('1.1.0');
        $update->prepare($file, $sum);
        $this->unpack($update);
        $update->apply();
        for ($i = 0; $i < 5; $i++) {
            $this->update()->rollback();
        }

        $copies = array_values(array_diff(scandir($this->data . '/update-backup') ?: [], ['.', '..']));
        self::assertCount(2, $copies);
        self::assertNotSame([], preg_grep('/^1\.1\.0-/', $copies), 'the one of the last switch is among them');
        foreach ($copies as $copy) {
            self::assertFileExists("$this->data/update-backup/$copy/sites/one.json");
            self::assertDirectoryDoesNotExist("$this->data/update-backup/$copy/vulnerabilities");
        }

        // a switch that fails still goes back, with what was read meanwhile left as it is
        $broken = $this->update(function (): bool {
            file_put_contents($this->data . '/sites/one.json', 'damaged');
            file_put_contents($this->data . '/vulnerabilities/source.jsonl', 'known and more');

            return false;
        });
        $this->refused(fn () => $broken->rollback(), 'did not answer');
        self::assertSame('as it was', file_get_contents($this->data . '/sites/one.json'));
        self::assertSame('known and more', file_get_contents($this->data . '/vulnerabilities/source.jsonl'));
    }

    /** @param (Closure(): bool)|null $answers */
    private function update(?Closure $answers = null, float $budget = 60.0): SelfUpdate
    {
        return new SelfUpdate($this->home, $this->data, $answers ?? static fn (): bool => true, $budget, (string) Home::active($this->home));
    }

    private function unpack(SelfUpdate $update): void
    {
        for ($i = 0; !$update->step(); $i++) {
            self::assertLessThan(1000, $i);
        }
    }

    private function refused(callable $work, string $message): void
    {
        $before = Home::active($this->home);
        try {
            $work();
            self::fail('accepted');
        } catch (PackageException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertSame($before, Home::active($this->home));
    }

    private function release(string $version): void
    {
        mkdir("$this->home/releases/$version/public", 0755, true);
        file_put_contents("$this->home/releases/$version/public/index.php", '<?php');
        file_put_contents("$this->home/releases/$version/release.json", (new Manifest($version, 1, []))->toJson());
    }

    /**
     * @param array<string, string> $extra
     * @return array{string, string} the file and its sum
     */
    private function package(string $version, string $composer = '{}', array $extra = []): array
    {
        $files = ['composer.json' => $composer, 'public/index.php' => "<?php // $version"] + $extra;
        $zip = new ZipWriter(1767225600);
        $list = [];
        foreach ($files as $name => $bytes) {
            $zip->addFile($name, $bytes);
            $list[$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mode' => 0644];
        }
        $zip->addFile(Manifest::FILE, (new Manifest($version, 1, $list))->toJson());
        is_dir($this->home . '/updates') || mkdir($this->home . '/updates');
        $file = "$this->home/updates/threadcare-$version.zip";
        file_put_contents($file, $zip->bytes());

        return [$file, (string) hash_file('sha256', $file)];
    }
}
