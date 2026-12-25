<?php

// Builds a release: php tools/build-release.php --version=X.Y.Z [--out=dist/release]
// Makes threadcare-X.Y.Z.zip, threadcare-install.php (the web installer: the same release behind a PHP program), the two connectors
// of the package as files of their own, and SHA256SUMS. Needs Composer on the path: the autoloader of the
// release comes from a `composer install --no-dev` in a clean temporary directory (so it has no development package and no
// trace of this checkout), and it needs the development install of this checkout for the classes that build the package.
declare(strict_types=1);

use ThreadCare\Core\Version;
use ThreadCare\Release\InstallerBuilder;
use ThreadCare\Release\ReleaseBuilder;
use ThreadCare\Release\ZipReader;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$version = null;
$out = $root . '/dist/release';
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--version=')) {
        $version = substr($argument, 10);
    } elseif (str_starts_with($argument, '--out=')) {
        $out = substr($argument, 6);
    } else {
        fwrite(STDERR, "usage: php tools/build-release.php --version=X.Y.Z [--out=directory]\n");
        exit(2);
    }
}
if ($version === null) {
    fwrite(STDERR, "usage: php tools/build-release.php --version=X.Y.Z [--out=directory]\n");
    exit(2);
}

function copyTree(string $from, string $to): void
{
    mkdir($to, 0755, true);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $file) {
        $target = $to . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($from) + 1));
        $file->isDir() ? @mkdir($target, 0755, true) : copy($file->getPathname(), $target);
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($path);
}

$work = sys_get_temp_dir() . '/threadcare-build-' . getmypid();
try {
    mkdir($work, 0755, true);
    copy("$root/composer.json", "$work/composer.json");
    copy("$root/composer.lock", "$work/composer.lock");
    copyTree("$root/src", "$work/src");
    copyTree("$root/satellites/shared", "$work/satellites/shared");
    passthru('cd ' . escapeshellarg($work) . ' && composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --quiet 2>&1', $code);
    if ($code !== 0) {
        throw new RuntimeException('composer install --no-dev failed');
    }
    $releases = new ReleaseBuilder($root, "$work/vendor", Version::DATA_FORMAT);
    $package = $releases->build($version);
    $installer = (new InstallerBuilder($root))->build($releases, $version);

    is_dir($out) || mkdir($out, 0755, true);
    file_put_contents("$out/" . $package->fileName(), $package->bytes);
    file_put_contents("$out/threadcare-install.php", $installer);
    // the connectors once more beside the package, the same bytes: what goes on a site is not looked for inside ThreadCare
    $zip = ZipReader::open("$out/" . $package->fileName());
    foreach ($zip->files() as $name => $entry) {
        if (str_starts_with($name, 'connectors/')) {
            file_put_contents("$out/" . basename($name), $zip->contents($entry));
        }
    }
    file_put_contents("$out/extendant.json", $releases->extendant());
    $sums = '';
    $names = array_merge(glob("$out/threadcare-*.zip") ?: [], is_file("$out/threadcare-install.php") ? ["$out/threadcare-install.php"] : []);
    sort($names);
    foreach ($names as $name) {
        $sums .= hash_file('sha256', $name) . '  ' . basename($name) . "\n";
    }
    file_put_contents("$out/SHA256SUMS", $sums);
    echo $package->fileName(), ': ', count($package->manifest->files) + 1, ' files, ', strlen($package->bytes), " bytes\n";
    echo 'SHA-256 ', $package->sha256, "\n";
    echo 'threadcare-install.php: ', strlen($installer), ' bytes, SHA-256 ', hash('sha256', $installer), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Build failed: ' . $e->getMessage() . "\n");
    removeTree($work);
    exit(1);
}
removeTree($work);
