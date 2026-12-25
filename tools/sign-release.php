<?php

// Signs a published release: php tools/sign-release.php <file of the private key> <version>
// Downloads the package with gh, signs it here and attaches threadcare-<version>.zip.sig to the release.
declare(strict_types=1);

require __DIR__ . '/../src/Release/PackageException.php';
require __DIR__ . '/../src/Release/Signature.php';
require __DIR__ . '/lib-passphrase.php';

use ThreadCare\Release\Signature;

[$key, $version] = [$argv[1] ?? '', ltrim($argv[2] ?? '', 'v')];
if (!is_file($key) || preg_match('/^\d+\.\d+\.\d+(-rc\.\d+)?$/D', $version) !== 1) {
    fwrite(STDERR, "usage: php tools/sign-release.php <file of the private key> <version>\n");
    exit(2);
}
$work = sys_get_temp_dir() . '/threadcare-sign-' . bin2hex(random_bytes(6));
mkdir($work, 0700);
$name = "threadcare-$version.zip";
$gh = static function (array $arguments): void {
    passthru('gh ' . implode(' ', array_map('escapeshellarg', $arguments)), $status);
    if ($status !== 0) {
        fwrite(STDERR, "gh failed.\n");
        exit(1);
    }
};
$gh(['release', 'download', "v$version", '--pattern', $name, '--dir', $work]);
$package = (string) file_get_contents("$work/$name");
$signature = Signature::sign($package, (string) file_get_contents($key), passphrase('Passphrase'));
// the same check as an installation makes, so that a wrong key shows here
if (!Signature::fits($package, $signature, (string) file_get_contents(Signature::PUBLIC_KEY))) {
    fwrite(STDERR, "This private key does not belong to src/Release/release-key.pem.\n");
    exit(1);
}
file_put_contents("$work/$name.sig", $signature);
$gh(['release', 'upload', "v$version", "$work/$name.sig", '--clobber']);
unlink("$work/$name.sig");
unlink("$work/$name");
rmdir($work);
echo "Signed: $name.sig is attached to the release v$version.\n";
