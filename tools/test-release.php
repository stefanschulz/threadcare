<?php

// Tries a release as a person would get it: php tools/test-release.php [--version=X.Y.Z] [--against=directory]
// With --against, the files in that directory (the ones that will be published) must be, byte for byte, the ones tested here.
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
$against = null;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--version=')) {
        $version = substr($argument, 10);
    } elseif (str_starts_with($argument, '--against=')) {
        $against = substr($argument, 10);
    } else {
        fwrite(STDERR, "usage: php tools/test-release.php [--version=X.Y.Z] [--against=directory]\n");
        exit(2);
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
    $connectors = array_map('basename', glob("$work/build1/threadcare-connector-*.zip") ?: []);
    check('the two connectors lie beside the package, with their sums', count($connectors) === 2 && array_filter($connectors, static fn (string $n): bool => !str_contains($sums, hash_file('sha256', "$work/build1/$n") . "  $n")) === []);
    if ($against !== null) {
        foreach (["threadcare-$version.zip", 'threadcare-install.php', 'SHA256SUMS', 'extendant.json', ...$connectors] as $name) {
            check("$name to publish is the one tested here", is_file("$against/$name") && is_file("$work/build1/$name") && hash_file('sha256', "$against/$name") === hash_file('sha256', "$work/build1/$name"));
        }
    }

    $zip = ZipReader::open($zips[1]);
    $manifest = Manifest::of($zip);
    check('the manifest says the version', $manifest->version === $version);
    $problems = $manifest->problems($zip);
    check('every file is what the manifest says', $problems === [], implode(', ', array_slice($problems, 0, 3)));
    $names = array_keys($zip->files());
    check('no test, no development package in it', array_filter($names, static fn (string $n): bool => preg_match('#^(tests/|docs/PHASE|vendor/(phpunit|phpstan|sebastian|nikic|myclabs|phar-io|theseer|staabm|php-parallel-lint)|\.docker/|\.git)#', $n) === 1) === []);
    check('the connectors are in it', array_filter($names, static fn (string $n): bool => str_starts_with($n, 'connectors/threadcare-connector-joomla-')) !== []);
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
    $ran = [];
    exec('php ' . escapeshellarg("$home/bin/threadcare") . ' cron run 2>&1', $ran, $code);
    check('the crontab command does the work of a call', $code === 0 && str_starts_with((string) ($ran[0] ?? ''), 'read 0, left 0') && is_file("$home/data/cron.lock"), implode(' ', $ran));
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
    // the update, through the web pages of the new installation and then on its command line
    $next = '9.9.11-test';
    $build($next, "$work/build4");
    $package = "$work/build4/threadcare-$next.zip";
    $sum = (string) hash_file('sha256', $package);

    $password = bin2hex(random_bytes(12));
    $codes = ThreadCare\Auth\RecoveryCodes::generate();
    (new ThreadCare\Auth\AccountStore("$newHome/data/account.json"))->setPassword('admin', $password);
    (new ThreadCare\Auth\TwoFactorStore("$newHome/data/two-factor.json"))->enable('admin', ThreadCare\Auth\Totp::newSecret(), $codes);
    @mkdir("$newHome/data/sites");
    file_put_contents("$newHome/data/sites/marker.txt", 'kept');

    // a key of this test in place of the one of the maintainer, the way a lost key is replaced by FTP
    $config = "$work/openssl.cnf";
    file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
    $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config];
    $pair = openssl_pkey_new($options);
    openssl_pkey_export($pair, $private, null, $options);
    $public = openssl_pkey_get_details($pair)['key'];
    $trust = static function () use ($newHome, $public): void {
        foreach (glob("$newHome/releases/*/src/Release") ?: [] as $folder) {
            file_put_contents("$folder/release-key.pem", $public);
        }
    };
    $signature = ThreadCare\Release\Signature::sign((string) file_get_contents($package), $private);
    $trust();

    $cookie = $csrf = '';
    $browse = static function (string $path, ?array $fields = null, ?string $upload = null, ?string $signed = null) use ($port, &$cookie, &$csrf): array {
        $http = ['ignore_errors' => true, 'timeout' => 60, 'follow_location' => 0, 'header' => "Cookie: $cookie\r\n"];
        if ($fields !== null) {
            $fields += ['csrf' => $csrf];
            $http['method'] = 'POST';
            if ($upload === null) {
                $http['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
                $http['content'] = http_build_query($fields);
            } else {
                $http['header'] .= "Content-Type: multipart/form-data; boundary=tc-test\r\n";
                $http['content'] = '';
                foreach ($fields as $name => $value) {
                    $http['content'] .= "--tc-test\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
                }
                $http['content'] .= "--tc-test\r\nContent-Disposition: form-data; name=\"package\"; filename=\"p.zip\"\r\nContent-Type: application/zip\r\n\r\n" . file_get_contents($upload) . "\r\n";
                if ($signed !== null) {
                    $http['content'] .= "--tc-test\r\nContent-Disposition: form-data; name=\"signature\"; filename=\"p.sig\"\r\nContent-Type: application/octet-stream\r\n\r\n$signed\r\n";
                }
                $http['content'] .= "--tc-test--\r\n";
            }
        }
        $body = (string) @file_get_contents('http://127.0.0.1:' . ($port + 1) . '/' . $path, false, stream_context_create(['http' => $http]));
        $headers = $http_response_header ?? [];
        foreach ($headers as $line) {
            if (preg_match('/^Set-Cookie:\s*(tc_session=[^;]+)/i', $line, $m) === 1) {
                $cookie = $m[1];
            }
        }
        if (preg_match('/name="csrf" value="([^"]+)"/', $body, $m) === 1) {
            $csrf = $m[1];
        }

        return [$body, $headers[0] ?? ''];
    };
    $at = '?page=system&part=update';
    $unpackAndApply = static function () use ($browse, $at): string {
        [$page] = $browse($at);
        for ($i = 0; $i < 200 && str_contains($page, 'value="continue"'); $i++) {
            $browse($at, ['step' => 'continue']);
            [$page] = $browse($at);
        }
        check('it is verified and unpacked', str_contains($page, 'verified and unpacked'), substr(strip_tags($page), -300));
        [$page] = $browse($at, ['step' => 'apply']);

        return $page;
    };

    $browse('?page=login', ['password' => $password]);
    $browse('');
    $browse('', ['code' => $codes[0]]);
    [$page] = $browse($at);
    check('System has the page for updates', str_contains($page, 'Verify the package'));
    $begin = ['step' => 'begin', 'password' => $password];
    [$page] = $browse($at, ['password' => 'not the password', 'code' => $codes[1]] + $begin, $package, $signature);
    check('a session without the password begins no update', str_contains($page, 'password or the code is not right') && !is_file("$newHome/updates/state.json"));
    [$page] = $browse($at, ['code' => $codes[1]] + $begin, $package, ThreadCare\Release\Signature::sign('something else', $private));
    check('a wrong signature is refused', str_contains($page, 'signature does not fit') && Home::active($newHome) === $version);
    [, $status] = $browse($at, ['code' => $codes[2]] + $begin, $package, $signature);
    check('an uploaded package with its signature is taken', str_contains($status, ' 303'), $status);
    check('nothing is switched before the person says so', Home::active($newHome) === $version);
    $page = $unpackAndApply();
    check('the switch checks itself over the web and is done', str_contains($page, "ThreadCare $next is in place") && Home::active($newHome) === $next, substr(strip_tags($page), -300));
    [$page] = $browse($at);
    check('the new version answers', str_contains($page, "This is ThreadCare $next"));
    check('the data is kept', file_get_contents("$newHome/data/sites/marker.txt") === 'kept');
    check('the previous release stays', is_dir("$newHome/releases/$version"));
    [, $status] = $browse('?health=guess');
    check('the health address says nothing without its token', str_contains($status, ' 404'), $status);

    // a release that starts and does not answer
    $broken = '9.9.12-test';
    $good = ZipReader::open($package);
    $writer = new ThreadCare\Release\ZipWriter(ThreadCare\Release\ReleaseBuilder::TIME);
    $list = [];
    foreach ($good->files() as $name => $entry) {
        if ($name === Manifest::FILE) {
            continue;
        }
        $bytes = $name === 'public/index.php' ? '<?php http_response_code(500); exit;' : $good->contents($entry);
        $list[$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mode' => $entry->mode];
        $writer->addFile($name, $bytes, $entry->mode);
    }
    $writer->addFile(Manifest::FILE, (new Manifest($broken, 1, $list))->toJson());
    file_put_contents("$newHome/updates/threadcare-$broken.zip", $writer->bytes());
    file_put_contents("$newHome/updates/threadcare-$broken.zip.sig", ThreadCare\Release\Signature::sign($writer->bytes(), $private));
    $trust();
    [, $status] = $browse($at, ['step' => 'begin', 'file' => "threadcare-$broken.zip", 'password' => $password, 'code' => $codes[3]]);
    check('a package from the updates directory is taken', str_contains($status, ' 303'), $status);
    $page = $unpackAndApply();
    check('a version that does not answer is rolled back by itself', str_contains($page, 'did not answer') && Home::active($newHome) === $next, substr(strip_tags($page), -300));
    $browse($at, ['step' => 'cancel']);
    [$page] = $browse($at);
    check('and the old one goes on answering', str_contains($page, "This is ThreadCare $next"));

    check('going back is offered', str_contains($page, "Go back to $version"));
    [$page] = $browse($at, ['step' => 'rollback', 'password' => $password, 'code' => $codes[4]]);
    check('going back works', str_contains($page, "ThreadCare $version is in place") && Home::active($newHome) === $version, substr(strip_tags($page), -300));

    $cli = [];
    exec('php ' . escapeshellarg("$newHome/bin/threadcare") . ' self-update ' . escapeshellarg($package) . ' --sha256=' . $sum . ' 2>&1', $cli, $cliCode);
    check('the command line updates, and checks through the launcher', $cliCode === 0 && Home::active($newHome) === $next, implode(' ', $cli));
    $cli = [];
    exec('php ' . escapeshellarg("$newHome/bin/threadcare") . ' self-update --rollback 2>&1', $cli, $cliCode);
    check('and goes back', $cliCode === 0 && Home::active($newHome) === $version, implode(' ', $cli));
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
