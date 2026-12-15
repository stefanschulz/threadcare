<?php

// Tries a release as a person would get it: php tools/test-release.php [--version=X.Y.Z]
// Builds the release twice (the bytes must be the same), reads the package and checks it against its manifest, unpacks it into a
// clean directory, and starts the program from there: the command line, and the web interface on PHP's built-in server.
// The whole program must run from the unpacked files alone; it never looks into this checkout.
declare(strict_types=1);

use ThreadCare\Release\Manifest;
use ThreadCare\Release\ZipReader;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$version = '9.9.9-test';
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--version=')) {
        $version = substr($argument, 10);
    }
}

$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '  ok  ' : ' FAIL ') . $what . ($ok || $detail === '' ? '' : " ($detail)") . "\n";
    $failures += $ok ? 0 : 1;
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

$work = sys_get_temp_dir() . '/threadcare-test-release-' . getmypid();
mkdir($work, 0755, true);
$server = null;
try {
    $zips = [];
    foreach ([1, 2] as $n) {
        passthru('php ' . escapeshellarg("$root/tools/build-release.php") . ' --version=' . escapeshellarg($version) . ' --out=' . escapeshellarg("$work/build$n") . ' >/dev/null', $code);
        $zips[$n] = "$work/build$n/threadcare-$version.zip";
        check("build $n", $code === 0 && is_file($zips[$n]));
    }
    check('two builds give the same bytes', is_file($zips[1]) && is_file($zips[2]) && hash_file('sha256', $zips[1]) === hash_file('sha256', $zips[2]));
    $sums = (string) @file_get_contents("$work/build1/SHA256SUMS");
    check('SHA256SUMS names the package with its sum', str_contains($sums, hash_file('sha256', $zips[1]) . '  threadcare-' . $version . '.zip'));

    $zip = ZipReader::open($zips[1]);
    $manifest = Manifest::of($zip);
    check('the manifest says the version', $manifest->version === $version);
    $problems = $manifest->problems($zip);
    check('every file is what the manifest says', $problems === [], implode(', ', array_slice($problems, 0, 3)));
    $names = array_keys($zip->files());
    check('no test, no development package in it', array_filter($names, static fn (string $n): bool => preg_match('#^(tests/|docs/PHASE|vendor/(phpunit|phpstan|sebastian|nikic|myclabs|phar-io|theseer|staabm|php-parallel-lint)|\.docker/|\.git)#', $n) === 1) === []);
    check('the connectors are in it', in_array('connectors/plg_system_threadcare-' . '0.2.0' . '.zip', $names, true) || array_filter($names, static fn (string $n): bool => str_starts_with($n, 'connectors/plg_system_threadcare-')) !== []);

    $home = "$work/home";
    foreach ($zip->files() as $name => $entry) {
        $target = "$home/$name";
        is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
        file_put_contents($target, $zip->contents($entry));
        chmod($target, $entry->mode);
    }
    $data = "$work/data";
    $env = 'THREADCARE_DATA=' . escapeshellarg($data) . ' ';
    exec($env . 'php ' . escapeshellarg("$home/bin/threadcare") . ' site list 2>&1', $lines, $code);
    check('the command line runs from the unpacked files', $code === 0, implode(' ', $lines));

    $stamped = (string) file_get_contents("$home/src/Core/Version.php");
    check('the version is stamped into the program', str_contains($stamped, "CURRENT = '$version'"));

    // the web interface: PHP's own server, the document root is public/ of the unpacked release
    $port = 18000 + getmypid() % 1000;
    $process = proc_open(
        ['php', '-S', "127.0.0.1:$port", '-t', "$home/public"],
        [0 => ['pipe', 'r'], 1 => ['file', "$work/server.log", 'w'], 2 => ['file', "$work/server.log", 'a']],
        $pipes,
        $home,
        ['THREADCARE_DATA' => $data] + getenv(),
    );
    $server = $process;
    $body = false;
    for ($i = 0; $i < 30 && $body === false; $i++) {
        usleep(100000);
        $body = @file_get_contents("http://127.0.0.1:$port/", false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 1, 'timeout' => 5]]));
    }
    $status = $http_response_header[0] ?? '';
    check('the web interface answers from the unpacked files', $body !== false && !str_contains($status, ' 500'), $status);
    check('and shows the setup page of a new installation', $body !== false && str_contains($body, 'Set up ThreadCare'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage());
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    removeTree($work);
}
echo $failures === 0 ? "Release OK\n" : "$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
