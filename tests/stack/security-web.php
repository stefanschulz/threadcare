<?php

// For security-test.sh, inside the tools container: walks through the web pages of an instance that is new, at
// http://127.0.0.1:8000, with the data directory THREADCARE_DATA.
declare(strict_types=1);

use ThreadCare\Auth\Totp;
use ThreadCare\Mail\MailSettings;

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
    echo $ok ? "ok    $what\n" : "FAIL  $what: " . substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($seen))), 0, 600) . "\n";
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
foreach (['wp' => 'wordpress7', 'j' => 'joomla6'] as $name => $site) {
    $pairing = (string) file_get_contents(dirname(__DIR__, 2) . "/.cache/stack/$site.pairing");
    [$status] = $call('?page=add', ['csrf' => $token, 'name' => $name, 'pairing' => $pairing]);
    $expect("$site is added", $status === 303, (string) $status);
}
$to = 'security-' . bin2hex(random_bytes(6)) . '@example.org';
(new MailSettings($to, 'threadcare@example.org', 'smtp', 'mailpit', 1025, 'none'))->save($data);

// the calls of the cron address, until both sources have been read through
for ($i = 1; $i <= 30; $i++) {
    $answer = (string) shell_exec('php bin/threadcare cron run 2>&1');
    $states = array_map(static fn (string $f): array => (array) json_decode((string) file_get_contents($f), true), glob("$data/vulnerabilities/*.json") ?: []);
    if (count($states) === 2 && array_all($states, static fn (array $s): bool => ($s['readAt'] ?? 0) > 0)) {
        break;
    }
    // the source did not answer once: ThreadCare would wait an hour, the walk does not
    foreach (glob("$data/vulnerabilities/*.json") ?: [] as $file) {
        $state = (array) json_decode((string) file_get_contents($file), true);
        if (($state['failedAt'] ?? 0) > 0) {
            echo '      ', basename($file), " did not answer at page {$state['page']}, asked again\n";
            file_put_contents($file, json_encode(['failedAt' => 0] + $state));
            sleep(5);
        }
    }
}
$expect("both sources are read through after $i calls", $i <= 30, $answer);
shell_exec('php bin/threadcare cron run 2>&1');

$mails = static fn (): array => array_column((array) (json_decode((string) file_get_contents('http://mailpit:8025/api/v1/search?query=' . rawurlencode("to:$to")), true)['messages'] ?? []), 'Subject');
$told = array_values(array_filter($mails(), static fn (string $s): bool => str_contains($s, 'known vulnerabilit')));
$expect('one mail tells of them: ' . ($told[0] ?? ''), count($told) === 1, implode(' | ', $mails()));
shell_exec('php bin/threadcare cron run 2>&1');
$expect('and not a second time', count(array_filter($mails(), static fn (string $s): bool => str_contains($s, 'known vulnerabilit'))) === 1);

$overview = $call('')[1];
$expect('the tile says so', str_contains($overview, 'known vulnerabilit') && str_contains($overview, 'Newest vulnerabilities'), $overview);
file_put_contents("$data/overview.html", $overview);
$list = $call('?page=vulnerabilities')[1];
file_put_contents("$data/vulnerabilities.html", $list);
$expect('the page lists the stand-in plugin', str_contains($list, '<strong>Contact Form 7</strong>') && str_contains($list, 'Source: '), $list);
// the Joomla site is one release behind: its core has records, and the update it offers ends them
$expect('the Joomla core is listed with its update', str_contains($list, '?page=site&amp;id=j"') && str_contains($list, 'update ready: '), $list);

preg_match_all('/name="site" value="([^"]+)"><input type="hidden" name="finding" value="([^"]+)"/', $list, $findings, PREG_SET_ORDER);
$token = $csrf($list);
foreach ($findings as [, $site, $finding]) {
    $call('?page=vulnerabilities', ['csrf' => $token, 'site' => $site, 'finding' => $finding, 'hidden' => '1']);
}
$overview = $call('')[1];
$expect(count($findings) . ' set aside: the tiles are quiet', $findings !== [] && !str_contains($overview, 'known vulnerabilit'), $overview);
$call('?page=vulnerabilities', ['csrf' => $token, 'site' => $findings[0][1] ?? '', 'finding' => $findings[0][2] ?? '', 'hidden' => '0']);
$expect('one brought back', str_contains($call('')[1], '1 known vulnerability'));

$call('?page=edit&id=wp', ['csrf' => $token, 'part' => 'rules', 'on' => '1', 'minor' => '1', 'wait' => '3', 'security' => '1']);
$page = $call('?page=site&id=wp')[1];
$expect('the site lets security updates go at once', preg_match('/name="security" value="1" checked/', $page) === 1, $page);
echo "ok    done\n";
