<?php

// Tries a release as a person would get it: php tools/test-release.php [--version=X.Y.Z]
// Builds the release twice (the bytes must be the same), reads the package and checks it against its manifest, unpacks it into a
// clean directory, and starts the program from there: the command line, and the web interface on PHP's built-in server.
// The whole program must run from the unpacked files alone; it never looks into this checkout.
declare(strict_types=1);

use ThreadCare\Release\Home;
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
    $build = static function (string $v, string $out) use ($root): bool {
        passthru('php ' . escapeshellarg("$root/tools/build-release.php") . ' --version=' . escapeshellarg($v) . ' --out=' . escapeshellarg($out) . ' >/dev/null', $code);

        return $code === 0 && is_file("$out/threadcare-$v.zip");
    };
    $zips = [1 => "$work/build1/threadcare-$version.zip", 2 => "$work/build2/threadcare-$version.zip"];
    check('build 1', $build($version, "$work/build1"));
    check('build 2', $build($version, "$work/build2"));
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
    check('the connectors are in it', array_filter($names, static fn (string $n): bool => str_starts_with($n, 'connectors/plg_system_threadcare-')) !== []);
    check('the stub and the launcher are in it', in_array('stub/index.php', $names, true) && in_array('stub/threadcare', $names, true));

    // the layout of docs/PHASE4.md 2.2, made by hand here (the installer makes it later): home with releases, pointer and
    // launcher, and a document root that holds the stub only
    $home = "$work/home";
    $docroot = "$work/docroot";
    mkdir("$home/bin", 0755, true);
    mkdir("$home/data", 0755, true);
    mkdir($docroot, 0755, true);
    $unpack = static function (ZipReader $z, string $to): void {
        foreach ($z->files() as $name => $entry) {
            $target = "$to/$name";
            is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
            file_put_contents($target, $z->contents($entry));
            chmod($target, $entry->mode);
        }
    };
    $unpack($zip, Home::releasePath($home, $version));
    copy(Home::releasePath($home, $version) . '/stub/threadcare', "$home/bin/threadcare");
    file_put_contents("$docroot/index.php", Home::stub((string) file_get_contents(Home::releasePath($home, $version) . '/stub/index.php'), $home));
    Home::activate($home, $version);
    $stamped = (string) file_get_contents(Home::releasePath($home, $version) . '/src/Core/Version.php');
    check('the version is stamped into the program', str_contains($stamped, "CURRENT = '$version'"));

    exec('php ' . escapeshellarg("$home/bin/threadcare") . ' site list 2>&1', $lines, $code);
    check('the command line runs through the launcher of the home', $code === 0, implode(' ', $lines));
    check('and its data is the data of the home', is_file("$home/data/version.json"));
    unlink("$home/data/version.json");

    // the web interface through the stub: PHP's own server, the document root holds index.php and nothing else
    $port = 18000 + getmypid() % 1000;
    $server = proc_open(
        ['php', '-S', "127.0.0.1:$port", '-t', $docroot],
        [0 => ['pipe', 'r'], 1 => ['file', "$work/server.log", 'w'], 2 => ['file', "$work/server.log", 'a']],
        $pipes,
        $home,
        getenv(),
    );
    $get = static function (string $path, array $headers = []) use ($port): array {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5, 'header' => implode("\r\n", $headers)]]);
        $body = @file_get_contents("http://127.0.0.1:$port$path", false, $context);

        return [$body, $http_response_header ?? []];
    };
    $body = false;
    $headers = [];
    for ($i = 0; $i < 30 && $body === false; $i++) {
        usleep(100000);
        [$body, $headers] = $get('/');
    }
    check('the web interface answers through the stub', $body !== false && !str_contains($headers[0] ?? '', ' 500'), $headers[0] ?? 'no answer');
    check('and shows the setup page of a new installation', $body !== false && str_contains($body, 'Set up ThreadCare'));
    check('the pages ask for the files of the release by its version', $body !== false && str_contains($body, "app.css?v=$version"));
    check('the data of the web interface is the data of the home', is_file("$home/data/version.json"));
    check('nothing but the stub lies in the document root', scandir($docroot) === ['.', '..', 'index.php']);

    [$css, $headers] = $get("/app.css?v=$version");
    $header = static fn (array $h, string $name): string => (string) current(array_map(static fn (string $l): string => trim(substr($l, strlen($name) + 1)), array_filter($h, static fn (string $l): bool => stripos($l, "$name:") === 0)));
    check('the stub serves app.css of the release', $css === file_get_contents(Home::releasePath($home, $version) . '/public/app.css') && str_starts_with($header($headers, 'Content-Type'), 'text/css'));
    check('with a cache that never expires, by version', str_contains($header($headers, 'Cache-Control'), 'immutable'));
    [, $again] = $get("/app.css?v=$version", ['If-None-Match: ' . $header($headers, 'ETag')]);
    check('and answers 304 to a browser that has it', str_contains($again[0] ?? '', ' 304'), $again[0] ?? '');
    [$font] = $get('/fonts/ibm-plex-sans-latin-400-normal.woff2?v=1');
    check('the fonts too', $font !== false && strlen($font) > 1000);
    [$other] = $get('/fonts/../../home/bin/threadcare');
    check('and nothing outside the whitelist', !str_contains((string) $other, 'THREADCARE_HOME'));
    [$other] = $get('/composer.json');
    check('no other file of the release', !str_contains((string) $other, 'stefanschulz/threadcare'));

    // an update is a new directory and a new pointer
    $next = '9.9.10-test';
    check('build of the next version', $build($next, "$work/build3"));
    $unpack(ZipReader::open("$work/build3/threadcare-$next.zip"), Home::releasePath($home, $next));
    Home::activate($home, $next);
    [$body] = $get('/');
    check('the next version runs after the pointer is rewritten', $body !== false && str_contains($body, "app.css?v=$next"));
    Home::activate($home, $version);
    [$body] = $get('/');
    check('and the first again when the pointer goes back', $body !== false && str_contains($body, "app.css?v=$version"));

    // data of a newer format: nothing starts, nothing is changed
    $file = "$home/data/version.json";
    file_put_contents($file, '{"dataFormat":99,"program":"99.0.0"}');
    [$body, $headers] = $get('/');
    check('data of a newer format stops the web interface', str_contains($headers[0] ?? '', ' 500') && str_contains((string) $body, 'format 99'), $headers[0] ?? '');
    exec('php ' . escapeshellarg("$home/bin/threadcare") . ' site list 2>&1', $refused, $code);
    check('and the command line', $code === 1 && str_contains(implode(' ', $refused), 'format 99'));
    check('and leaves the file alone', (string) file_get_contents($file) === '{"dataFormat":99,"program":"99.0.0"}');

    // the web installer: the same release behind a PHP program, put into an empty document root and followed page by page
    check('the installer is built the same way twice', hash_file('sha256', "$work/build1/threadcare-install.php") === hash_file('sha256', "$work/build2/threadcare-install.php"));
    exec('php -l ' . escapeshellarg("$work/build1/threadcare-install.php") . ' 2>&1', $lint, $lintCode);
    check('the installer is a valid PHP file', $lintCode === 0, implode(' ', $lint));
    exec('unzip -tq ' . escapeshellarg("$work/build1/threadcare-install.php") . ' 2>&1', $unzip, $unzipCode);
    check('and a valid ZIP archive', $unzipCode === 0, implode(' ', $unzip));

    $install = "$work/install";
    $site = "$install/docroot";
    $newHome = "$install/threadcare-home";
    mkdir($site, 0755, true);
    copy("$work/build1/threadcare-install.php", "$site/threadcare-install.php");
    $port2 = $port + 1;
    $server2 = proc_open(
        ['php', '-S', "127.0.0.1:$port2", '-t', $site],
        [0 => ['pipe', 'r'], 1 => ['file', "$work/server2.log", 'w'], 2 => ['file', "$work/server2.log", 'a']],
        $pipes2,
        $install,
        ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv(),
    );
    $send = static function (string $path, ?array $fields = null) use ($port2): array {
        $options = ['ignore_errors' => true, 'timeout' => 30];
        if ($fields !== null) {
            $options += ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => http_build_query($fields)];
        }
        $body = @file_get_contents("http://127.0.0.1:$port2$path", false, stream_context_create(['http' => $options]));

        return [$body === false ? '' : $body, $http_response_header[0] ?? ''];
    };
    $page = '';
    $status = '';
    for ($i = 0; $i < 30 && $page === ''; $i++) {
        usleep(100000);
        [$page, $status] = $send('/threadcare-install.php');
    }
    check('the installer asks for its key', str_contains($page, 'type the key') && str_contains($status, ' 200'), $status);
    $keyFile = (string) @file_get_contents("$site/threadcare-install-key.php");
    preg_match('/^ThreadCare installer key: (\S+)$/m', $keyFile, $m);
    $key = $m[1] ?? '';
    check('it made a key file that cannot be fetched as a page', $key !== '' && !str_contains((string) $send('/threadcare-install-key.php')[0], $key));

    [$page, $status] = $send('/threadcare-install.php', ['key' => 'wrong', 'step' => 'check']);
    check('a wrong key is refused', str_contains($status, ' 403') && !str_contains($page, 'Install ThreadCare ' . $version . '</button>'), $status);
    [$page] = $send('/threadcare-install.php', ['key' => $key, 'step' => 'check', 'home' => $newHome]);
    check('with the key it shows what the host allows', str_contains($page, 'Extension zlib') && str_contains($page, 'Install ThreadCare ' . $version));

    [$page] = $send('/threadcare-install.php', ['key' => $key, 'step' => 'install', 'home' => $newHome]);
    for ($i = 0; $i < 20 && str_contains($page, 'value="continue"'); $i++) {
        [$page] = $send('/threadcare-install.php', ['key' => $key, 'step' => 'continue', 'home' => $newHome]);
    }
    check('the installation runs to its end', str_contains($page, "ThreadCare $version is installed"), substr(strip_tags($page), 0, 200));
    check('the address answers with the setup page when the installer asks it', str_contains($page, 'answers with the setup page'));
    check('the installer and its key file removed themselves', !is_file("$site/threadcare-install.php") && !is_file("$site/threadcare-install-key.php"));
    check('the layout is there', Home::active($newHome) === $version && is_file("$newHome/bin/threadcare") && is_dir("$newHome/data") && is_file("$newHome/releases/$version/release.json") && is_dir("$newHome/updates"));
    check('the document root holds the stub and the rewrite only', array_values(array_diff(scandir($site) ?: [], ['.', '..'])) === ['.htaccess', 'index.php']);
    check('the launcher is executable', is_executable("$newHome/bin/threadcare"));
    [$page] = $send('/');
    check('the new installation shows its setup page', str_contains($page, 'Set up ThreadCare'));
    [$css] = $send("/app.css?v=$version");
    check('and serves its files', $css === file_get_contents("$newHome/releases/$version/public/app.css"));
    exec('php ' . escapeshellarg("$newHome/bin/threadcare") . ' doctor 2>&1', $doctor, $doctorCode);
    check('the command line of the new home runs', $doctorCode === 0, implode(' ', array_slice($doctor, -1)));
    [$page, $status] = $send('/threadcare-install.php');
    check('the installer is gone for good', !str_contains($page, 'type the key'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage());
} finally {
    foreach ([$server, $server2 ?? null] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    removeTree($work);
}
echo $failures === 0 ? "Release OK\n" : "$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
