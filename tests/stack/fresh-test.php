<?php

// The proof of stage 4 on a fresh host (docs/PHASE4.md, section 3). Started by tests/stack/fresh-test.sh in the tools container:
// the host is the service `fresh` (Apache, 5 seconds, 64 MB, nothing installed), its /var/www is mounted here as /fresh.
// Everything a person does goes over HTTP; the files are touched here only to arrange a state or to look at the result.
// Packages are signed with a key made for this run, which the installed releases are given in place of the maintainer's.
declare(strict_types=1);

use ThreadCare\Auth\AccountStore;
use ThreadCare\Auth\RecoveryCodes;
use ThreadCare\Auth\Totp;
use ThreadCare\Auth\TwoFactorStore;
use ThreadCare\Release\Home;
use ThreadCare\Release\Manifest;
use ThreadCare\Release\ReleaseBuilder;
use ThreadCare\Release\Signature;
use ThreadCare\Release\ZipReader;
use ThreadCare\Release\ZipWriter;
use ThreadCare\Schedule\Cron;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteStore;
use ThreadCare\Updating\Item;
use ThreadCare\Updating\Run;
use ThreadCare\Updating\RunStore;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

const SITE = '/fresh/html';
const HOME_HERE = '/fresh/private/threadcare-home';
const HOME_THERE = '/var/www/private/threadcare-home';
const DATA = HOME_HERE . '/data';

$failures = 0;
function check(string $what, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '  ok  ' : ' FAIL ') . $what . ($ok || $detail === '' ? '' : " ($detail)") . "\n";
    $failures += $ok ? 0 : 1;
}

/** what this script wrote belongs to the web server again */
function give(): void
{
    exec('chown -R 33:33 /fresh');
}

function active(): ?string
{
    clearstatcache();

    return Home::active(HOME_HERE);
}

// a key of this test in place of the one of the maintainer, the way a lost key is replaced by FTP
$config = tempnam(sys_get_temp_dir(), 'tc-openssl-');
file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
$options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config];
$pair = openssl_pkey_new($options);
if ($pair === false || !openssl_pkey_export($pair, $private, null, $options) || ($details = openssl_pkey_get_details($pair)) === false) {
    exit("Cannot make a key.\n");
}
$public = $details['key'];
unlink($config);

/** every release in the home trusts the key of this test */
function trust(): void
{
    global $public;
    foreach (glob(HOME_HERE . '/releases/*/src/Release') ?: [] as $folder) {
        file_put_contents("$folder/release-key.pem", $public);
    }
    give();
}

$cookie = $csrf = '';
/**
 * @param array<string, string>|null $fields
 * @return array{string, string} body and status line
 */
function browse(string $path, ?array $fields = null, ?string $upload = null, string $signature = ''): array
{
    global $cookie, $csrf;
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
            $http['content'] .= "--tc-test\r\nContent-Disposition: form-data; name=\"signature\"; filename=\"p.sig\"\r\nContent-Type: application/octet-stream\r\n\r\n$signature\r\n--tc-test--\r\n";
        }
    }
    $body = (string) @file_get_contents('http://fresh/' . ltrim($path, '/'), false, stream_context_create(['http' => $http]));
    $headers = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []); // @phpstan-ignore nullCoalesce.variable
    foreach ($headers as $line) {
        if (preg_match('/^Set-Cookie:\s*(tc_session=[^;]+)/i', $line, $m) === 1) {
            $cookie = $m[1];
        }
    }
    if (preg_match('/name="csrf" value="([^"]+)"/', $body, $m) === 1) {
        $csrf = $m[1];
    }

    return [$body, $headers[0] ?? ''];
}

function cron(string $when, string $expect = ''): void
{
    $path = (new Cron(DATA))->path();
    give();
    [$body, $status] = browse($path);
    $ok = str_contains($status, ' 200') && ($expect === '' ? !str_contains($body, 'busy') : $body === $expect);
    check("the cron address $when", $ok, "$status $body");
}

const AT = '?page=system&part=update';
$password = bin2hex(random_bytes(12));
$codes = RecoveryCodes::generate(30);

function code(): string
{
    global $codes;

    return (string) array_shift($codes);
}

/** @return array{string, string} */
function begin(string $package, ?string $signature = null): array
{
    global $password, $private;
    browse(AT);
    $signature ??= Signature::sign((string) file_get_contents($package), $private);

    return browse(AT, ['step' => 'begin', 'password' => $password, 'code' => code()], $package, $signature);
}

function unpacked(): bool
{
    [$page] = browse(AT);
    for ($i = 0; $i < 200 && str_contains($page, 'value="continue"'); $i++) {
        browse(AT, ['step' => 'continue']);
        [$page] = browse(AT);
    }

    return str_contains($page, 'verified and unpacked');
}

function refused(string $what, string $package, string $says, ?string $signature = null): void
{
    $before = active();
    [$page, $status] = begin($package, $signature);
    clearstatcache();
    check($what, !str_contains($status, ' 303') && ($says === '' || str_contains($page, $says)) && active() === $before && !is_file(HOME_HERE . '/updates/state.json'), "$status " . substr(strip_tags($page), -300));
}

$work = sys_get_temp_dir() . '/threadcare-fresh-' . getmypid();
mkdir($work);
try {
    $zip = [];
    foreach (['0.1.0', '0.1.1', '0.1.2'] as $v) {
        passthru('php ' . escapeshellarg("$root/tools/build-release.php") . " --version=$v --out=$work/$v >/dev/null", $code);
        $zip[$v] = "$work/$v/threadcare-$v.zip";
        check("build $v", $code === 0 && is_file($zip[$v]));
    }

    echo "-- installation\n";
    copy("$work/0.1.0/threadcare-install.php", SITE . '/threadcare-install.php');
    give();
    [$page] = browse('threadcare-install.php');
    check('the installer asks for its key', str_contains($page, 'type the key'));
    preg_match('/^ThreadCare installer key: (\S+)$/m', (string) file_get_contents(SITE . '/threadcare-install-key.php'), $m);
    $key = ['key' => $m[1] ?? '', 'home' => HOME_THERE];
    // no home given: the one the installer proposes, on a host where PHP may not look above the document root
    [$page] = browse('threadcare-install.php', ['key' => $key['key'], 'step' => 'check']);
    check('it proposes the private directory beside the document root', str_contains($page, 'value="' . HOME_THERE . '"'), substr(strip_tags($page), 0, 600));
    check('and PHP warns about nothing', !str_contains($page, 'Warning'), substr(strip_tags($page), 0, 600));
    check('the host is good enough', str_contains($page, 'Install ThreadCare 0.1.0'), substr(strip_tags($page), 0, 600));
    [$page] = browse('threadcare-install.php', $key + ['step' => 'install']);
    for ($i = 0; $i < 40 && str_contains($page, 'value="continue"'); $i++) {
        [$page] = browse('threadcare-install.php', $key + ['step' => 'continue']);
    }
    check('the installation runs to its end, in 5 seconds and 64 MB a request', str_contains($page, 'ThreadCare 0.1.0 is installed'), substr(strip_tags($page), 0, 400));
    check('0.1.0 is active', active() === '0.1.0');
    trust();
    check('the installer removed itself', !is_file(SITE . '/threadcare-install.php') && !is_file(SITE . '/threadcare-install-key.php'));
    [$page] = browse('');
    check('the setup page is shown', str_contains($page, 'Set up ThreadCare'));
    cron('answers before the setup');

    (new AccountStore(DATA . '/account.json'))->setPassword('admin', $password);
    (new TwoFactorStore(DATA . '/two-factor.json'))->enable('admin', Totp::newSecret(), $codes);
    @mkdir(DATA . '/sites');
    file_put_contents(DATA . '/sites/marker.txt', 'kept');
    give();
    browse('?page=login');
    browse('?page=login', ['password' => $password]);
    browse('');
    browse('', ['code' => code()]);
    [$page] = browse(AT);
    check('signed in', str_contains($page, 'Verify the package'), substr(strip_tags($page), -300));
    cron('answers after the setup');

    echo "-- refusals\n";
    refused('a package with a signature of something else is refused', $zip['0.1.1'], 'signature does not fit', Signature::sign('something else', $private));
    $source = ZipReader::open($zip['0.1.1']);
    $remake = static function (string $version, callable $change, array $extra = []) use ($source): string {
        $writer = new ZipWriter(ReleaseBuilder::TIME);
        $list = [];
        foreach ($source->files() as $name => $entry) {
            if ($name === Manifest::FILE) {
                continue;
            }
            $bytes = $change($name, $source->contents($entry));
            $list[$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mode' => $entry->mode];
            $writer->addFile($name, $bytes, $entry->mode);
        }
        foreach ($extra as $name => $bytes) {
            $list[$name] = ['sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mode' => 0644];
            $writer->addFile($name, $bytes, 0644);
        }
        $writer->addFile(Manifest::FILE, (new Manifest($version, 1, $list))->toJson());

        return $writer->bytes();
    };
    $same = static fn (string $name, string $bytes): string => $bytes;
    // the writer refuses such a name, so it is written into the finished archive
    file_put_contents("$work/escape.zip", str_replace('xx/outside.php', '../outside.php', $remake('0.1.1', $same, ['xx/outside.php' => '<?php'])));
    refused('a package with a path out of the release is refused', "$work/escape.zip", '');
    check('and nothing was written outside', !is_file(HOME_HERE . '/releases/outside.php') && !is_file(HOME_HERE . '/outside.php'));
    cron('answers after refused packages');

    echo "-- update\n";
    [$page, $status] = begin($zip['0.1.1']);
    check('0.1.1 with its signature is taken', str_contains($status, ' 303'), "$status " . substr(strip_tags($page), -300));
    check('it is unpacked in steps', unpacked());
    trust();
    cron('answers while a package waits for the switch');

    $lock = fopen(DATA . '/cron.lock', 'c');
    check('(a cron call is made to last)', $lock !== false && flock($lock, LOCK_EX | LOCK_NB));
    [$page] = browse(AT, ['step' => 'apply']);
    check('no switch while the cron address is at work', str_contains($page, 'cron address is at work') && active() === '0.1.0', substr(strip_tags($page), -300));
    cron('leaves while the lock is held, as it is during a switch', "busy\n");
    if ($lock !== false) {
        fclose($lock);
    }

    $sites = new SiteStore(DATA);
    $sites->save(new Site('example', 'Example', 'https://example.org/?threadcare=1', str_repeat('c', 64)));
    $runs = new RunStore(DATA);
    $run = new Run('20260101-000000-abcd', 'example', 'hand', time(), [new Item('plugin', 'x', '1', '2')]);
    $run->state = Run::RUNNING;
    $runs->save($run);
    give();
    [$page] = browse(AT, ['step' => 'apply']);
    check('no switch while the update of a site is going', str_contains($page, 'update of a site is going on') && active() === '0.1.0', substr(strip_tags($page), -300));
    $sites->remove('example');
    exec('rm -rf ' . escapeshellarg(DATA . '/runs/example'));

    [$page] = browse(AT, ['step' => 'apply']);
    check('the switch is done, checked by the host asking itself', str_contains($page, 'ThreadCare 0.1.1 is in place') && active() === '0.1.1', substr(strip_tags($page), -300));
    [$page] = browse(AT);
    check('0.1.1 answers', str_contains($page, 'This is ThreadCare 0.1.1'));
    check('the data is kept', file_get_contents(DATA . '/sites/marker.txt') === 'kept');
    check('0.1.0 stays', is_dir(HOME_HERE . '/releases/0.1.0'));
    cron('answers after the update');

    echo "-- a broken release\n";
    file_put_contents("$work/broken.zip", $remake('0.1.2', static fn (string $name, string $bytes): string => $name === 'public/index.php' ? '<?php http_response_code(500); exit;' : $bytes));
    [, $status] = begin("$work/broken.zip");
    check('the broken 0.1.2 is taken', str_contains($status, ' 303'), $status);
    check('and unpacked', unpacked());
    trust();
    [$page] = browse(AT, ['step' => 'apply']);
    check('it is rolled back by itself', str_contains($page, 'did not answer') && active() === '0.1.1', substr(strip_tags($page), -300));
    browse(AT, ['step' => 'cancel']);
    [$page] = browse(AT);
    check('0.1.1 answers again', str_contains($page, 'This is ThreadCare 0.1.1'));
    check('the data is as it was', file_get_contents(DATA . '/sites/marker.txt') === 'kept');
    cron('answers after the rollback');

    echo "-- older versions and newer data\n";
    refused('a downgrade without confirmation is refused', $zip['0.1.0'], 'older');
    [$page] = browse(AT);
    [$page] = browse(AT, ['step' => 'rollback', 'password' => $password, 'code' => code()]);
    check('going back to 0.1.0 works', str_contains($page, 'ThreadCare 0.1.0 is in place') && active() === '0.1.0', substr(strip_tags($page), -300));
    cron('answers after going back');

    $format = (string) file_get_contents(DATA . '/version.json');
    file_put_contents(DATA . '/version.json', (string) preg_replace('/\d+/', '999', $format, 1));
    $newer = (string) file_get_contents(DATA . '/version.json');
    give();
    [$page, $status] = browse(AT);
    check('data of a newer format is refused', !str_contains($status, ' 200') && !str_contains($page, 'Verify the package'), $status);
    check('and left as it is', file_get_contents(DATA . '/version.json') === $newer);
    [, $status] = browse((new Cron(DATA))->path());
    check('the cron address does not work on it either', !str_contains($status, ' 200'), $status);
    file_put_contents(DATA . '/version.json', $format);
    give();
    cron('answers when the data fits again');
} catch (Throwable $e) {
    check('no exception', false, $e::class . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
}
exec('rm -rf ' . escapeshellarg($work));
$failures = (int) $GLOBALS['failures']; // counted by check()
echo $failures === 0 ? "Fresh host OK\n" : "$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
