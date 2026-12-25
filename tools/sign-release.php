<?php

// Signs a release and publishes it: php tools/sign-release.php <file of the private key> <version>
// The workflow leaves the release as a draft. This builds the package again from the tag of this clone, in the tools
// container, and signs only if the draft holds exactly those bytes: what was changed on GitHub does not get a signature.
// Then it attaches threadcare-<version>.zip.sig and publishes the release. Needs git, gh and a running Docker.
declare(strict_types=1);

require __DIR__ . '/../src/Release/PackageException.php';
require __DIR__ . '/../src/Release/Signature.php';
require __DIR__ . '/lib-passphrase.php';

use ThreadCare\Release\PackageException;
use ThreadCare\Release\Signature;

[$key, $version] = [$argv[1] ?? '', ltrim($argv[2] ?? '', 'v')];
if (!is_file($key) || preg_match('/^\d+\.\d+\.\d+(-rc\.\d+)?$/D', $version) !== 1) {
    fwrite(STDERR, "usage: php tools/sign-release.php <file of the private key> <version>\n");
    exit(2);
}
$key = (string) realpath($key);
$root = dirname(__DIR__);
$name = "threadcare-$version.zip";
// below the checkout, so that the container sees it; git ignores .cache
$folder = '.cache/sign/' . bin2hex(random_bytes(6));
$work = "$root/$folder";
mkdir($work, 0700, true);
register_shutdown_function(static function () use ($work): void {
    $inside = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($inside as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($work);
});

$run = static function (array $command, string $failed) use ($root): void {
    // without a shell, and with an input of their own: what waits on ours is the passphrase
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $root);
    if ($process !== false) {
        fclose($pipes[0]);
    }
    if ($process === false || proc_close($process) !== 0) {
        fwrite(STDERR, "$failed\n");
        exit(1);
    }
};

// the tag of this clone, not one fetched now: it is what the maintainer released
$run(['git', 'archive', '--format=tar', "--output=$folder/source.tar", "refs/tags/v$version"], "There is no tag v$version in this clone.");
$run(['gh', 'release', 'download', "v$version", '--pattern', $name, '--dir', "$folder/published"], "The package of v$version could not be downloaded.");
echo "Building v$version from its tag to compare ...\n";
$build = "mkdir /app/$folder/source && tar -xf /app/$folder/source.tar -C /app/$folder/source && cd /app/$folder/source"
    . " && composer install --no-interaction --no-progress --quiet && php tools/build-release.php --version=$version --out=/app/$folder/built";
$run(['docker', 'compose', '-f', '.docker/docker-compose.yml', '--profile', 'tools', 'run', '--rm', '-T', '--no-deps', 'tools', 'sh', '-c', $build], 'The build failed. Is Docker running?');

$package = (string) file_get_contents("$work/built/$name");
$published = (string) file_get_contents("$work/published/$name");
if ($package === '' || !hash_equals(hash('sha256', $package), hash('sha256', $published))) {
    fwrite(STDERR, "The package on GitHub is not what the tag v$version builds here. Nothing was signed; do not publish it.\n"
        . '  on GitHub: ' . hash('sha256', $published) . "\n  built here: " . hash('sha256', $package) . "\n");
    exit(1);
}
echo "The package on GitHub is byte for byte the one built here.\n";

try {
    $signature = Signature::sign($package, (string) file_get_contents($key), passphrase('Passphrase'));
} catch (PackageException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
// the same check as an installation makes, so that a wrong key shows here
if (!Signature::fits($package, $signature, (string) file_get_contents(Signature::PUBLIC_KEY))) {
    fwrite(STDERR, "This private key does not belong to src/Release/release-key.pem.\n");
    exit(1);
}
file_put_contents("$work/$name.sig", $signature);
$run(['gh', 'release', 'upload', "v$version", "$folder/$name.sig", '--clobber'], 'The signature could not be attached; the release is as it was.');
$run(['gh', 'release', 'edit', "v$version", '--draft=false'], 'The signature is attached, but the release could not be published. Publish it on GitHub.');
echo "Signed and published: v$version.\n";
