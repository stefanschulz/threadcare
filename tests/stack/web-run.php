<?php

// For web-run-test.sh, inside the tools container: walks through the web pages of an instance that is new, at
// http://127.0.0.1:8000, with the data directory THREADCARE_DATA: an account, the WordPress 7 site, and an update.
declare(strict_types=1);

use ThreadCare\Auth\Totp;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$data = (string) getenv('THREADCARE_DATA');
$cookies = [];

/**
 * @param array<string, string>|null $form null for GET
 * @return array{int, string, string} status, page, where a redirect points
 */
$call = static function (string $path, ?array $form = null) use (&$cookies): array {
    $jar = implode('; ', array_map(static fn (string $n, string $v): string => "$n=$v", array_keys($cookies), $cookies));
    $page = (string) file_get_contents("http://127.0.0.1:8000/$path", false, stream_context_create(['http' => [
        'method' => $form === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://127.0.0.1:8000\r\nCookie: $jar\r\n",
        'content' => $form === null ? '' : http_build_query($form),
        'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 120,
    ]]));
    $location = '';
    foreach ($http_response_header as $line) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $match) === 1) {
            $cookies[$match[1]] = $match[2];
        }
        if (stripos($line, 'Location: ') === 0) {
            $location = substr($line, 10);
        }
    }
    preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $match);

    return [(int) ($match[1] ?? 0), $page, $location];
};
$expect = static function (string $what, bool $ok, string $seen = ''): void {
    echo $ok ? "ok    $what\n" : "FAIL  $what: " . substr(trim(strip_tags($seen)), 0, 600) . "\n";
};
$csrf = static function (string $page): string {
    preg_match('/name="csrf" value="([^"]+)"/', $page, $match);

    return $match[1] ?? '';
};

$password = 'test-' . bin2hex(random_bytes(12));
$call('');
preg_match('/[0-9a-f]{64}/', (string) file_get_contents("$data/setup-key.php"), $key);
$call('', ['key' => $key[0] ?? '', 'password' => $password, 'repeat' => $password]);
$call('?page=login', ['password' => $password]);
$page = $call('')[1];
preg_match('#Key: <code>([A-Z2-7 ]+)</code>#', $page, $secret);
$call('', ['csrf' => $csrf($page), 'code' => Totp::code(str_replace(' ', '', $secret[1] ?? ''), Totp::step(time()))]);
$token = $csrf($call('?page=add')[1]);
$pairing = (string) file_get_contents(dirname(__DIR__, 2) . '/.cache/stack/wordpress7.pairing');
[$status, , $where] = $call('?page=add', ['csrf' => $token, 'name' => 'wp', 'pairing' => $pairing]);
$expect('the site is added', $status === 303 && $where === '?page=site&id=wp', "$status $where");

$page = $call('?page=site&id=wp')[1];
$expect('without a backup choice nothing can be chosen', str_contains($page, 'No backup source is chosen'), $page);
$call('?page=edit&id=wp', ['csrf' => $token, 'name' => 'wp', 'pairing' => '', 'backup' => 'none', 'check' => '']);
$page = $call('?page=site&id=wp')[1];
file_put_contents("$data/site.html", $page);
$expect('the updates can be chosen', str_contains($page, 'value="plugin tcpatch/tcpatch.php"') && str_contains($page, 'Update selected'), $page);
$expect('a major update is not to be had', preg_match('#value="plugin tcmajor/tcmajor.php" disabled#', $page) === 1, $page);

$chosen = ['csrf' => $token, 'c0' => 'plugin tcpatch/tcpatch.php', 'c1' => 'theme tctheme'];
$page = $call('?page=confirm&id=wp', $chosen)[1];
file_put_contents("$data/confirm.html", $page);
$expect('the confirmation says that there is no backup', str_contains($page, 'no backup') && str_contains($page, 'tctheme'), $page);
[$status, $page] = $call('?page=start&id=wp', ['c0' => $chosen['c0']]);
$expect('without the token nothing starts', $status === 403, "$status");
[$status, $page, $where] = $call('?page=start&id=wp', $chosen);
$expect('the run starts', $status === 303 && str_starts_with($where, '?page=run&id=wp&run='), "$status $where $page");
$expect('the overview shows it', str_contains($call('')[1], '>Updating</span>'));
$expect('a second one does not start', $call('?page=start&id=wp', $chosen)[2] === '?page=site&id=wp');

$run = substr($where, strlen('?page=run&id=wp&run='));
$page = $call($where)[1];
file_put_contents("$data/run-running.html", $page);
for ($i = 0; $i < 20 && str_contains($page, 'data-auto'); $i++) {
    $call("?page=step&id=wp&run=$run", ['csrf' => $token]);
    $page = $call($where)[1];
}
file_put_contents("$data/run-done.html", $page);
$expect('the run ends well', str_contains($page, 'Update done') && substr_count($page, '>done</span>') === 2, $page);
$expect('the history lists it', str_contains($call('?page=site&id=wp')[1], '2 of 2 updated'));
