<?php

// For web-run-test.sh, inside the tools container: walks through the web pages of an instance that is new, at
// http://127.0.0.1:8000, with the data directory THREADCARE_DATA: the proof of stage 2 (docs/PHASE2.md 1). The WordPress
// site is backed up by the ThreadSafe of the stack, the Joomla sites are updated without a backup.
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

// what a confirmation page sends on: every chosen component with the version it showed
$confirmed = static function (string $page): array {
    preg_match_all('/<input type="hidden" name="([cu]\d+)" value="([^"]*)">/', $page, $fields);

    return array_combine($fields[1], array_map('html_entity_decode', $fields[2]));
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

$page = $call('?page=updates&id=wp')[1];
$expect('without a backup choice nothing can be chosen', str_contains($page, 'No backup source is chosen'), $page);
$answer = $call('?page=system&part=backup', ['csrf' => $token, 'name' => 'ts', 'pairing' => (string) file_get_contents(dirname(__DIR__, 2) . '/.cache/stack/threadsafe.tsc')]);
$expect('ThreadSafe is paired and names its profile', $answer[0] === 200 && str_contains($answer[1], '/srv/site'), $answer[1]);
$call('?page=edit&id=wp', ['csrf' => $token, 'part' => 'backup', 'backup' => 'threadsafe:ts/wp7']);
file_put_contents("$data/site.html", $call('?page=site&id=wp')[1]);
$expect('the site page leads to the updates', str_contains($call('?page=site&id=wp')[1], 'href="?page=updates&amp;id=wp"'));
$page = $call('?page=updates&id=wp')[1];
file_put_contents("$data/updates.html", $page);
$expect('the updates can be chosen', str_contains($page, 'value="plugin tcpatch/tcpatch.php"') && str_contains($page, 'Update selected'), $page);
$expect('a major update is not to be had', preg_match('#value="plugin tcmajor/tcmajor.php" disabled#', $page) === 1, $page);

$chosen = ['csrf' => $token, 'c0' => 'plugin tcpatch/tcpatch.php', 'c1' => 'theme tctheme'];
$page = $call('?page=confirm&id=wp', $chosen)[1];
$confirm = $page;
file_put_contents("$data/confirm.html", $page);
$expect('the confirmation names the backup', str_contains($page, 'First ThreadSafe backs up the profile') && str_contains($page, 'tctheme'), $page);
[$status, $page] = $call('?page=start&id=wp', ['c0' => $chosen['c0']]);
$expect('without the token nothing starts', $status === 403, "$status");
$call('?page=start&id=wp', ['csrf' => $token, 'c0' => 'plugin tcpatch/tcpatch.php 0.9']);
$answer = $call('?page=updates&id=wp')[1];
$expect('an offer that is not the confirmed one starts nothing', str_contains($answer, 'was confirmed as 0.9'), $answer);
$chosen = ['csrf' => $token] + $confirmed($confirm);
[$status, $page, $where] = $call('?page=start&id=wp', $chosen);
$expect('the run starts', $status === 303 && str_starts_with($where, '?page=run&id=wp&run='), "$status $where $page");
$expect('the overview shows it', str_contains($call('')[1], '>Updating</span>'));
$expect('a second one does not start', $call('?page=start&id=wp', $chosen)[2] === '?page=updates&id=wp');

$run = substr($where, strlen('?page=run&id=wp&run='));
$page = $call($where)[1];
file_put_contents("$data/run-running.html", $page);
for ($i = 0; $i < 300 && str_contains($page, 'data-auto'); $i++) {
    $call("?page=step&id=wp&run=$run", ['csrf' => $token]);
    $page = $call($where)[1];
    if (str_contains($page, 'data-auto="5000"')) {
        sleep(1);
    }
}
file_put_contents("$data/run-done.html", $page);
$expect('the run ends well', str_contains($page, 'Update done') && substr_count($page, '>done</span>') === 2, $page);
$expect('behind a backup by ThreadSafe', str_contains($page, 'written and complete') && str_contains($page, 'http://threadsafe/profiles/wp7/backups/'), $page);
$expect('the site page has the way to the history', str_contains($call('?page=site&id=wp')[1], '>History</a>'));
$call('?page=edit&id=wp', ['csrf' => $token, 'part' => 'rules', 'on' => '1', 'minor' => '1', 'wait' => '3']);
$expect('the rules are turned on', str_contains($call('?page=site&id=wp')[1], 'patch and minor updates, after 3 days'));
$expect('the updates page says what they will do', str_contains($call('?page=updates&id=wp')[1], 'by hand: major'));
file_put_contents("$data/rules.html", $call('?page=updates&id=wp')[1]);
$expect('the time zone is set under System', str_contains($call('?page=system&part=automatic', ['csrf' => $token, 'zone' => 'Europe/Berlin', 'd1' => '1', 'from' => '02:00', 'to' => '05:00'])[1], 'Saved.'));
file_put_contents("$data/system.html", $call('?page=system&part=automatic')[1]);
file_put_contents("$data/site.html", $call('?page=site&id=wp')[1]);
$schedule = $call('?page=schedule')[1];
file_put_contents("$data/schedule.html", $schedule);
$expect('the schedule shows the site with its rules and window', str_contains($schedule, 'Times in Europe/Berlin') && str_contains($schedule, 'aria-pressed="true"') && str_contains($schedule, 'patches and minor') && str_contains($schedule, 'Mon 02:00 to 05:00'), $schedule);
$call('?page=schedule', ['csrf' => $token, 'do' => 'off', 's_wp' => '1']);
$expect('it turns the rules of ticked sites off', str_contains($call('?page=schedule')[1], 'Saved for 1 site.') && str_contains($call('?page=site&id=wp')[1], 'Automatic updates'), $call('?page=schedule')[1]);
$pending = $call('?page=pending')[1];
file_put_contents("$data/pending.html", $pending);
$expect('the updates of all sites are on one page', str_contains($pending, 'formaction="?page=review"') && str_contains($pending, 'name="pick" value="minor"'), $pending);
$expect('a box is there to choose from', preg_match('/name="u0" value="(wp\|[^"]+)"/', $pending, $box) === 1, $pending);
$reviewed = $call('?page=review', ['csrf' => $token, 'u0' => html_entity_decode($box[1] ?? '')])[1];
$expect('the review names the site and goes on to start', str_contains($reviewed, 'action="?page=startall"') && str_contains($reviewed, 'Update now'), $reviewed);
$call('?page=edit&id=wp', ['csrf' => $token, 'part' => 'rules', 'wait' => '3']);
$expect('the history lists it', str_contains($call('?page=updates&id=wp')[1], '2 of 2 updated'));

// follows a run to its end and returns its page
$follow = static function (string $site, array $form) use ($call, $token, $confirmed): string {
    $form = ['csrf' => $token] + $confirmed($call("?page=confirm&id=$site", $form)[1]);
    $where = $call("?page=start&id=$site", $form)[2];
    $page = $call($where)[1];
    for ($i = 0; $i < 300 && str_contains($page, 'data-auto'); $i++) {
        $call(str_replace('page=run', 'page=step', $where), ['csrf' => $token]);
        $page = $call($where)[1];
        if (str_contains($page, 'data-auto="5000"')) {
            sleep(1);
        }
    }

    return $page;
};
$add = static function (string $name, string $service) use ($call, $token): void {
    $pairing = (string) file_get_contents(dirname(__DIR__, 2) . "/.cache/stack/$service.pairing");
    $call('?page=add', ['csrf' => $token, 'name' => $name, 'pairing' => $pairing]);
    $call("?page=edit&id=$name", ['csrf' => $token, 'part' => 'backup', 'backup' => 'none']);
};

// a Joomla site
$add('joomla', 'joomla5');
$page = $follow('joomla', ['csrf' => $token, 'c0' => 'extension plugin:content:tcpatch:0', 'c1' => 'theme template::tctemplate:0']);
$expect('Joomla: a run ends well', str_contains($page, 'Update done') && substr_count($page, '>done</span>') === 2, $page);

// the updates of all sites on one page: a run for each of two sites started together, finished by the cron address alone
$cron = ltrim((new ThreadCare\Schedule\Cron($data))->path(), '/');
$all = $call('?page=pending')[1];
file_put_contents("$data/pending-two.html", $all);
$expect('the page of all updates lists both sites', str_contains($all, '>wp</a>') && str_contains($all, '>joomla</a>'), $all);
$together = ['csrf' => $token, 'u0' => 'wp|plugin tcminor/tcminor.php', 'u1' => 'joomla|extension plugin:content:tcbroken:0'];
$expect('both have a box to choose', str_contains($all, 'value="wp|plugin tcminor/tcminor.php"') && str_contains($all, 'value="joomla|extension plugin:content:tcbroken:0"'), $all);
$reviewed = $call('?page=review', $together)[1];
$expect('the review names both', str_contains($reviewed, '<h2>wp</h2>') && str_contains($reviewed, '<h2>joomla</h2>') && str_contains($reviewed, 'Update now'), $reviewed);
$expect('Update now starts them and follows them', $call('?page=startall', ['csrf' => $token] + $confirmed($reviewed))[2] === '?page=pending&follow=1');
$page = $call('?page=pending&follow=1')[1];
file_put_contents("$data/pending-running.html", $page);
$expect('the page says a run is going and renews itself', str_contains($page, 'is running') && str_contains($page, 'http-equiv="refresh"'), $page);
for ($i = 0; $i < 60 && str_contains($page, 'is running'); $i++) {
    $call($cron);
    $page = $call('?page=pending')[1];
    sleep(2);
}
$expect('the cron address alone finishes both', !str_contains($page, 'is running') && !str_contains($page, 'waits for you'), $page);
foreach (['wp', 'joomla'] as $site) {
    $history = $call("?page=updates&id=$site")[1];
    $expect("$site: the history says it was started together", str_contains($history, 'started together: done'), $history);
}

// a site that allows the report only
$add('report', 'joomla6');
$page = $call('?page=updates&id=report')[1];
$expect('report only: nothing can be chosen', str_contains($page, 'The site allows none of these') && !str_contains($page, 'Update selected'), $page);

// a failed update: the site is stopped, and a mail goes out
$mailbox = 'proof-' . bin2hex(random_bytes(6)) . '@example.org';
$call('?page=system&part=mail', [
    'csrf' => $token, 'to' => $mailbox, 'from' => 'threadcare@example.org', 'summary' => 'weekly',
    'transport' => 'smtp', 'host' => 'mailpit', 'port' => '1025', 'security' => 'none',
]);
$call('?page=check&id=wp', ['csrf' => $token]);
$chosen = ['csrf' => $token, 'c0' => 'plugin tcfatal/tcfatal.php', 'c1' => 'plugin tcbroken/tcbroken.php'];
$page = $follow('wp', $chosen);
$expect('a broken site fails the run', str_contains($page, 'Update failed') && str_contains($page, 'check after the update failed'), $page);
$found = json_decode((string) file_get_contents('http://mailpit:8025/api/v1/search?query=' . rawurlencode("to:$mailbox")), true);
$subject = is_array($found) ? (string) ($found['messages'][0]['Subject'] ?? '') : '';
$expect('the backup of the failed update is held', str_contains($page, 'ThreadSafe holds the backup'), $page);
$expect('the mail went out', $subject === 'ThreadCare: an update failed', $subject);
$expect('the overview asks for a person', str_contains($call('')[1], '>Needs you</span>'));
$expect('nothing else is updated', $call('?page=start&id=wp', $chosen)[2] === '?page=updates&id=wp');
preg_match('#\?page=run&amp;id=wp&amp;run=([A-Za-z0-9-]+)#', $call('?page=updates&id=wp')[1], $last);
$call('?page=tick&id=wp&run=' . ($last[1] ?? ''), ['csrf' => $token, 'sure' => '1']);
$expect('ticked off, the site is free again', !str_contains($call('')[1], '>Needs you</span>'));
$page = $call('?page=run&id=wp&run=' . ($last[1] ?? ''))[1];
$expect('and the backup is released', !str_contains($page, 'still held'), $page);

// the activity (docs/PHASE6.md): what was done above is on its page, and the cron's own readings are not
$activity = $call('?page=system&part=activity')[1];
file_put_contents("$data/activity.html", $activity);
$expect('the activity tells of the runs', str_contains($activity, 'Update run started') && str_contains($activity, 'Update run finished'), $activity);
$expect('and of the ones started together', str_contains($activity, 'started together with other sites'), $activity);
$expect('the failed run is marked and says why', str_contains($activity, 'class="bad">Update run failed'), $activity);
$expect('the tick of a person is there', str_contains($activity, 'Failed update run ticked off'), $activity);
$expect('so are the sites that were added and the mail that was set', str_contains($activity, 'Site added') && str_contains($activity, 'Mail settings changed'), $activity);
$expect('a reading by hand is there', str_contains($activity, 'Site read by hand'), $activity);
$expect('the readings of the cron address are not', !str_contains($activity, 'All sites read'), $activity);
$expect('an entry leads to its run', preg_match('#href="\?page=run&amp;id=wp&amp;run=[A-Za-z0-9-]+">Details</a>#', $activity) === 1, $activity);
$only = $call('?page=system&part=activity&site=joomla')[1];
$expect('narrowed to one site, only that site is left', str_contains($only, '>joomla</a>') && !str_contains($only, '>wp</a>'), $only);
$expect('the overview shows the last entries', str_contains($call('')[1], '<h2>Recent activity</h2>'));
