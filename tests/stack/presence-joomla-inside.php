<?php

// Runs inside a Joomla test site, for presence-test-joomla.sh: makes users of its own, logs them in and asks the connector.
declare(strict_types=1);

use ThreadCare\Protocol\SecretFile;
use ThreadCare\Protocol\Signature;

$configFile = '/var/www/html/configuration.php';
require $configFile;
require '/var/www/html/plugins/system/threadcare/shared/load.php';

$config = new JConfig();
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$p = $config->dbprefix;
$secret = (new SecretFile('/var/www/html/plugins/system/threadcare/data/secret.php'))->readOrCreate();

/** A browser with its own cookies. */
$browser = static function (): object {
    return new class () {
        private \CurlHandle $curl;

        public function __construct()
        {
            $this->curl = curl_init();
            curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60]);
        }

        public function get(string $path): string
        {
            curl_setopt_array($this->curl, [CURLOPT_URL => "http://localhost$path", CURLOPT_HTTPGET => true]);

            return (string) curl_exec($this->curl);
        }

        /** Sends a form with the token of the page before. */
        public function submit(string $path, array $fields): void
        {
            $page = $this->get($path);
            preg_match('/"csrf.token":"([a-f0-9]{32})"/', $page, $m) || preg_match('/name="([a-f0-9]{32})" value="1"/', $page, $m);
            curl_setopt_array($this->curl, [CURLOPT_URL => "http://localhost$path", CURLOPT_POSTFIELDS => http_build_query($fields + [$m[1] ?? '' => 1])]);
            curl_exec($this->curl);
        }
    };
};

$forget = static function () use ($db, $p): void {
    $ids = "SELECT id FROM {$p}users WHERE username LIKE 'threadcare-there-%'";
    foreach (['user_usergroup_map' => 'user_id', 'user_profiles' => 'user_id'] as $table => $column) {
        $db->query("DELETE FROM {$p}$table WHERE $column IN ($ids)");
    }
    $db->query("DELETE FROM {$p}users WHERE username LIKE 'threadcare-there-%'");
    $db->query("DELETE FROM {$p}session");
};

$login = static function (string $name, int $group, bool $backend) use ($db, $p, $browser): object {
    $password = bin2hex(random_bytes(16));
    $hash = $db->real_escape_string(password_hash($password, PASSWORD_BCRYPT));
    $db->query("INSERT INTO {$p}users (name, username, email, password, block, registerDate, params) "
        . "VALUES ('$name', '$name', '$name@example.com', '$hash', 0, NOW(), '{}')");
    $user = $db->insert_id;
    $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ($user, $group)");
    $db->query("INSERT INTO {$p}user_profiles (user_id, profile_key, profile_value, ordering) VALUES ($user, 'mfa.dontshow', '1', 0)");

    $visitor = $browser();
    if ($backend) {
        $visitor->submit('/administrator/index.php', ['option' => 'com_login', 'task' => 'login', 'username' => $name, 'passwd' => $password]);
    } else {
        $visitor->submit('/index.php?option=com_users&view=login', ['option' => 'com_users', 'task' => 'user.login', 'username' => $name, 'password' => $password]);
    }
    if ((int) $db->query("SELECT COUNT(*) FROM {$p}session WHERE userid = $user AND guest = 0")->fetch_row()[0] === 0) {
        fwrite(STDERR, "  $name could not log in.\n");
    }

    return $visitor;
};

/** The call as ThreadCare makes it: status and body. */
$ask = static function () use ($secret): array {
    $body = '{"call":"presence"}';
    $uri = '/index.php?threadcare=1';
    $headers = [];
    foreach (Signature::headers($secret, 'POST', $uri, $body) as $name => $value) {
        $headers[] = is_int($name) ? $value : "$name: $value";
    }
    $curl = curl_init("http://localhost$uri");
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
    $answer = (string) curl_exec($curl);

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer];
};

$failed = 0;
$expect = static function (string $what, ?int $active) use ($ask, &$failed): void {
    [$status, $answer] = $ask();
    $data = json_decode($answer, true);
    $ok = $active === null ? $status !== 200 : $status === 200 && ($data['active'] ?? null) === $active;
    echo '  ', $ok ? 'ok  ' : 'FAIL', '  ', $what, $ok ? '' : ": $status " . substr($answer, 0, 200), "\n";
    $failed += $ok ? 0 : 1;
};

$configured = file_get_contents($configFile);
$forget();
try {
    $expect('nobody to begin with', 0);
    $login('threadcare-there-member', 2, false);
    $expect('a registered visitor does not count', 0);
    $login('threadcare-there-author', 3, false);
    $expect('an author in the frontend counts', 1);
    $super = $login('threadcare-there-super', 8, true);
    $expect('a Super User in the backend counts too', 2);
    $db->query("UPDATE {$p}session SET time = time - 1000");
    $expect('not after a quarter of an hour', 0);
    $super->get('/administrator/index.php?option=com_cpanel');
    $expect('a page of the backend makes them count again', 1);

    // a site without the session table: the connector must not say "nobody"
    chmod($configFile, 0644);
    file_put_contents($configFile, preg_replace(
        ['/\$session_handler = \'[a-z]+\';/', '/\$session_metadata = (true|false);/'],
        ['$session_handler = \'filesystem\';', '$session_metadata = false;'],
        $configured
    ));
    sleep(3);
    $expect('without a session table it does not guess', null);
} finally {
    chmod($configFile, 0644);
    file_put_contents($configFile, $configured);
    chmod($configFile, 0444);
    $forget();
}
exit($failed === 0 ? 0 : 1);
