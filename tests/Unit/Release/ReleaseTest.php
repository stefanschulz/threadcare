<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Release\Manifest;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\ReleaseBuilder;
use ThreadCare\Release\ZipReader;
use ThreadCare\Release\ZipWriter;

final class ReleaseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tc-release-test-' . getmypid() . '-' . bin2hex(random_bytes(3));
        $this->put('bin/threadcare', "#!/usr/bin/env php\n<?php echo 1;\n");
        $this->put('public/index.php', '<?php // front');
        $this->put('public/app.css', 'body{}');
        $this->put('public/.htaccess', 'Require all granted');
        $this->put('src/Core/Version.php', "<?php\nfinal class Version\n{\n    public const string CURRENT = '0.1.0-dev';\n}\n");
        $this->put('src/Other.php', '<?php // other');
        $this->put('stub/index.php', '<?php // stub');
        $this->put('stub/threadcare', '<?php // launcher');
        $this->put('satellites/shared/Shared.php', '<?php // shared');
        $this->put('satellites/joomla/plg_system_threadcare/threadcare.xml', '<extension><version>1.2.3</version></extension>');
        $this->put('satellites/joomla/plg_system_threadcare/threadcare.php', '<?php // joomla');
        $this->put('satellites/wordpress/threadcare-connector/threadcare-connector.php', "<?php\n/*\n * Version: 4.5.6\n */\n");
        foreach (['.htaccess', 'composer.json', 'LICENSE', 'README.md', 'INSTALL.md', 'CHANGELOG.md', 'docs/WEB.md', 'docs/CONNECTOR.md'] as $f) {
            $this->put($f, "file $f\n");
        }
        $this->put('vendor-made/autoload.php', '<?php // autoload');
        $this->put('vendor-made/composer/x.php', '<?php // x');
        // what must stay out
        $this->put('tests/Unit/SomeTest.php', '<?php // test');
        $this->put('docs/PHASE9.md', 'plan');
        $this->put('data/sites/secret.json', '{"secret":1}');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testAReleaseHoldsTheProgramTheVendorAndTheConnectorsAndNothingElse(): void
    {
        $package = $this->builder()->build('1.0.0');
        $names = array_keys(ZipReader::fromBytes($package->bytes)->files());

        foreach (['bin/threadcare', 'public/index.php', 'stub/index.php', 'stub/threadcare', 'stub/htaccess', 'src/Other.php', 'satellites/shared/Shared.php', 'vendor/autoload.php', 'vendor/composer/x.php',
            'INSTALL.md', 'docs/WEB.md', 'release.json', 'connectors/threadcare-connector-joomla-1.2.3.zip', 'connectors/threadcare-connector-wordpress-4.5.6.zip'] as $expected) {
            self::assertContains($expected, $names);
        }
        self::assertNotContains('public/.htaccess', $names, 'a release does not open its own public directory');
        foreach ($names as $name) {
            self::assertDoesNotMatchRegularExpression('#^(tests/|data/|docs/PHASE)#', $name, 'what does not belong is left out');
        }
    }

    public function testTheVersionIsStampedIntoTheProgram(): void
    {
        $zip = ZipReader::fromBytes($this->builder()->build('2.3.4-rc.1')->bytes);
        $version = $zip->find('src/Core/Version.php');
        self::assertNotNull($version);

        self::assertStringContainsString("CURRENT = '2.3.4-rc.1'", $zip->contents($version));
        self::assertSame('2.3.4-rc.1', Manifest::of($zip)->version);
    }

    public function testTheSameSourcesGiveTheSameBytesAndAnotherVersionGivesAnother(): void
    {
        $a = $this->builder()->build('1.0.0');
        $b = $this->builder()->build('1.0.0');

        self::assertSame($a->bytes, $b->bytes);
        self::assertSame($a->sha256, hash('sha256', $a->bytes));
        self::assertNotSame($a->sha256, $this->builder()->build('1.0.1')->sha256);
        self::assertSame('threadcare-1.0.0.zip', $a->fileName());
    }

    public function testTheConnectorArchivesAreInstallableAndHoldTheSharedFiles(): void
    {
        $zip = ZipReader::fromBytes($this->builder()->build('1.0.0')->bytes);
        $joomla = $zip->find('connectors/threadcare-connector-joomla-1.2.3.zip');
        $wordpress = $zip->find('connectors/threadcare-connector-wordpress-4.5.6.zip');
        self::assertNotNull($joomla);
        self::assertNotNull($wordpress);

        self::assertSame(['shared/Shared.php', 'threadcare.php', 'threadcare.xml'], $this->names(ZipReader::fromBytes($zip->contents($joomla))));
        self::assertSame(
            ['threadcare-connector/shared/Shared.php', 'threadcare-connector/threadcare-connector.php'],
            $this->names(ZipReader::fromBytes($zip->contents($wordpress))),
        );
    }

    public function testExtendantIsToldWhichArchiveIsWhich(): void
    {
        $json = $this->builder()->extendant();

        self::assertSame(['type' => 'download', 'element' => 'threadcare', 'name' => 'ThreadCare', 'packages' => [
            ['type' => 'joomla', 'element' => 'threadcare', 'version' => '1.2.3', 'zip' => 'threadcare-connector-joomla-1.2.3.zip', 'targetplatform' => '[56]\\..*'],
            ['type' => 'wordpress', 'element' => 'threadcare-connector', 'version' => '4.5.6', 'zip' => 'threadcare-connector-wordpress-4.5.6.zip'],
        ]], json_decode($json, true));
    }

    public function testExtendantIsToldWhatPeopleAreToReadAboutAConnector(): void
    {
        $this->put('satellites/joomla/plg_system_threadcare/language/en-GB/plg_system_threadcare.sys.ini', "PLG_SYSTEM_THREADCARE=\"System - X\"\nPLG_SYSTEM_THREADCARE_DESCRIPTION=\"Reads (updates).\"\n");
        $this->put('satellites/wordpress/threadcare-connector/threadcare-connector.php', "<?php\n/**\n * Plugin Name: X Connector\n * Description: Reads them.\n * Version: 4.5.6\n */\n");

        $packages = json_decode($this->builder()->extendant(), true)['packages'];

        self::assertSame(['System - X', 'Reads (updates).'], [$packages[0]['name'], $packages[0]['description']]);
        self::assertSame(['X Connector', 'Reads them.'], [$packages[1]['name'], $packages[1]['description']]);
    }

    public function testTheLauncherIsExecutableAndTheRestIsNot(): void
    {
        $manifest = Manifest::of(ZipReader::fromBytes($this->builder()->build('1.0.0')->bytes));

        self::assertSame(0755, $manifest->files['bin/threadcare']['mode']);
        self::assertSame(0644, $manifest->files['src/Other.php']['mode']);
    }

    public function testAPackageIsWhatItsManifestSays(): void
    {
        $zip = ZipReader::fromBytes($this->builder()->build('1.0.0')->bytes);

        self::assertSame([], Manifest::of($zip)->problems($zip));
    }

    public function testAChangedFileAMissingFileAndAnExtraFileAreFound(): void
    {
        $good = ZipReader::fromBytes($this->builder()->build('1.0.0')->bytes);
        $manifest = Manifest::of($good);

        $other = new ZipWriter(ReleaseBuilder::TIME);
        foreach ($good->files() as $name => $entry) {
            if ($name === 'src/Other.php') {
                $other->addFile($name, '<?php // changed');
            } elseif ($name !== 'public/app.css') {
                $other->addFile($name, $good->contents($entry));
            }
        }
        $other->addFile('src/Planted.php', '<?php // planted');
        $zip = ZipReader::fromBytes($other->bytes());

        self::assertEqualsCanonicalizing(['different: src/Other.php', 'missing: public/app.css', 'not listed: src/Planted.php'], $manifest->problems($zip));
    }

    public function testTheManifestIsReadAndWrittenAndRefusesWhatIsWrong(): void
    {
        $manifest = new Manifest('1.0.0', 1, ['a' => ['sha256' => str_repeat('a', 64), 'size' => 3, 'mode' => 0644]]);
        self::assertEquals($manifest, Manifest::fromJson($manifest->toJson()));

        foreach ([
            'not json' => 'nonsense',
            'another program' => '{"program":"threadsafe","version":"1.0.0","dataFormat":1,"files":{"a":{"sha256":"' . str_repeat('a', 64) . '","size":1,"mode":420}}}',
            'no files' => '{"program":"threadcare","version":"1.0.0","dataFormat":1,"files":{}}',
            'a bad version' => '{"program":"threadcare","version":"one","dataFormat":1,"files":{"a":{"sha256":"' . str_repeat('a', 64) . '","size":1,"mode":420}}}',
            'a path out' => '{"program":"threadcare","version":"1.0.0","dataFormat":1,"files":{"../a":{"sha256":"' . str_repeat('a', 64) . '","size":1,"mode":420}}}',
            'a bad sum' => '{"program":"threadcare","version":"1.0.0","dataFormat":1,"files":{"a":{"sha256":"abc","size":1,"mode":420}}}',
            'no data format' => '{"program":"threadcare","version":"1.0.0","files":{"a":{"sha256":"' . str_repeat('a', 64) . '","size":1,"mode":420}}}',
        ] as $why => $json) {
            try {
                Manifest::fromJson($json);
                self::fail("accepted: $why");
            } catch (PackageException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAPackageWithoutAManifestIsNotAThreadCareRelease(): void
    {
        $writer = new ZipWriter(ReleaseBuilder::TIME);
        $writer->addFile('x', 'y');

        $this->expectException(PackageException::class);
        Manifest::of(ZipReader::fromBytes($writer->bytes()));
    }

    public function testNotAVersionIsRefused(): void
    {
        $this->expectException(PackageException::class);
        $this->builder()->build('latest');
    }

    public function testVersionsAreRecognised(): void
    {
        self::assertTrue(Manifest::isVersion('1.2.3'));
        self::assertTrue(Manifest::isVersion('0.1.0-dev'));
        self::assertTrue(Manifest::isVersion('1.0.0-rc.1'));
        self::assertFalse(Manifest::isVersion('1.2'));
        self::assertFalse(Manifest::isVersion('v1.2.3'));
        self::assertFalse(Manifest::isVersion('1.2.3; rm'));
    }

    private function builder(): ReleaseBuilder
    {
        return new ReleaseBuilder($this->dir, $this->dir . '/vendor-made', 1);
    }

    private function put(string $name, string $contents): void
    {
        is_dir(dirname("$this->dir/$name")) || mkdir(dirname("$this->dir/$name"), 0755, true);
        file_put_contents("$this->dir/$name", $contents);
    }

    /** @return list<string> */
    private function names(ZipReader $zip): array
    {
        $names = array_map('strval', array_keys($zip->files()));
        sort($names, SORT_STRING);

        return $names;
    }
}
