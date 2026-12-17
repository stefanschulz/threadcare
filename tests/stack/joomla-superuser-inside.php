<?php

/**
 * Runs inside a Joomla test site (see joomla-superuser-test.sh): logs into the backend as a member of the group "Administrator",
 * who may edit plugins but is not a Super User, and as a Super User, and asks what each of them can see and change in the
 * settings of the connector. Puts the plugin, its secret and the users back as it found them.
 */

require '/var/www/html/configuration.php';

$config = new JConfig();
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$p = $config->dbprefix;
$where = "WHERE type = 'plugin' AND folder = 'system' AND element = 'threadcare'";
$plugin = $db->query("SELECT extension_id, enabled, params FROM {$p}extensions $where")->fetch_assoc();
if ($plugin === null) {
    fwrite(STDERR, "The connector is not installed here.\n");
    exit(2);
}
$id = (int) $plugin['extension_id'];
$secretFile = '/var/www/html/plugins/system/threadcare/data/secret.php';
$secretBefore = is_file($secretFile) ? file_get_contents($secretFile) : null;

$set = static function (int $pairing, string $allows, int $enabled = 1) use ($db, $p, $where): void {
    $params = $db->real_escape_string(json_encode(['pairing' => $pairing, 'allows' => $allows]));
    $db->query("UPDATE {$p}extensions SET enabled = $enabled, params = '$params', checked_out = NULL $where");
};
$params = static function () use ($db, $p, $where): array {
    return json_decode($db->query("SELECT params FROM {$p}extensions $where")->fetch_row()[0], true) + ['pairing' => null, 'allows' => null];
};

$forgetUsers = static function () use ($db, $p): void {
    $ids = "SELECT id FROM {$p}users WHERE username LIKE 'threadcare-probe-%'";
    foreach (['user_usergroup_map' => 'user_id', 'user_profiles' => 'user_id', 'session' => 'userid'] as $table => $column) {
        $db->query("DELETE FROM {$p}$table WHERE $column IN ($ids)");
    }
    $db->query("DELETE FROM {$p}users WHERE username LIKE 'threadcare-probe-%'");
};

/** A logged-in browser: get() and post() on the backend, with its own cookies and the form token of the last page. */
$login = static function (string $name, int $group) use ($db, $p): object {
    $password = bin2hex(random_bytes(16));
    $hash = $db->real_escape_string(password_hash($password, PASSWORD_BCRYPT));
    $db->query("INSERT INTO {$p}users (name, username, email, password, block, registerDate, params) "
        . "VALUES ('$name', '$name', '$name@example.com', '$hash', 0, NOW(), '{}')");
    $user = $db->insert_id;
    $db->query("INSERT INTO {$p}user_usergroup_map (user_id, group_id) VALUES ($user, $group)");
    $db->query("INSERT INTO {$p}user_profiles (user_id, profile_key, profile_value, ordering) VALUES ($user, 'mfa.dontshow', '1', 0)");

    $browser = new class () {
        private \CurlHandle $curl;
        private string $token = '';

        public function __construct()
        {
            $this->curl = curl_init();
            curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 60]);
        }

        public function get(string $query): string
        {
            curl_setopt_array($this->curl, [CURLOPT_URL => "http://localhost/administrator/index.php$query", CURLOPT_HTTPGET => true]);

            return $this->read();
        }

        public function post(string $query, array $fields): string
        {
            curl_setopt_array($this->curl, [
                CURLOPT_URL => "http://localhost/administrator/index.php$query",
                CURLOPT_POSTFIELDS => http_build_query($fields + [$this->token => 1]),
            ]);

            return $this->read();
        }

        private function read(): string
        {
            $body = (string) curl_exec($this->curl);
            if (preg_match('/"csrf.token":"([a-f0-9]{32})"/', $body, $m) || preg_match('/name="([a-f0-9]{32})" value="1"/', $body, $m)) {
                $this->token = $m[1];
            }

            return $body;
        }
    };
    $browser->get('');
    $browser->post('', ['option' => 'com_login', 'task' => 'login', 'username' => $name, 'passwd' => $password]);

    return $browser;
};

$failed = 0;
$check = static function (string $what, bool $ok) use (&$failed): void {
    clearstatcache(); // the secret is made and deleted by Apache
    echo '  ', $ok ? 'ok  ' : 'FAIL', '  ', $what, "\n";
    $failed += $ok ? 0 : 1;
};
$open = static fn (object $browser): string => $browser->get("?option=com_plugins&task=plugin.edit&extension_id=$id");
$save = static function (object $browser, int $pairing, string $allows) use ($open, $id): void {
    $open($browser);
    $browser->post("?option=com_plugins&view=plugin&layout=edit&extension_id=$id", [
        'task' => 'plugin.apply',
        'jform' => ['extension_id' => $id, 'folder' => 'system', 'element' => 'threadcare', 'enabled' => 1, 'ordering' => 1, 'access' => 1, 'params' => ['pairing' => $pairing, 'allows' => $allows]],
    ]);
    $browser->post("?option=com_plugins&view=plugin&layout=edit&extension_id=$id", ['task' => 'plugin.cancel', 'jform' => ['extension_id' => $id]]);
};

$forgetUsers();
try {
    $admin = $login('threadcare-probe-admin', 7);
    $super = $login('threadcare-probe-super', 8);

    $set(1, 'report');
    $page = $open($admin);
    $check('the Administrator can open the settings of the plugin (else this test proves nothing)', str_contains($page, 'jform[params]'));

    echo "Administrator\n";
    $check('does not see the pairing string', !str_contains($page, 'tc1:'));
    @unlink($secretFile);
    $open($admin);
    clearstatcache();
    $check('does not make a secret by opening the settings', !is_file($secretFile));

    $set(1, 'report');
    $save($admin, 1, 'everything');
    $check('cannot raise what ThreadCare may do', $params()['allows'] === 'report');

    file_put_contents($secretFile, "<?php exit;\n// " . bin2hex(random_bytes(32)) . "\n");
    $set(1, 'report');
    $save($admin, 0, 'report');
    clearstatcache();
    $check('cannot switch pairing off', (int) $params()['pairing'] === 1 && is_file($secretFile));

    $set(0, 'report');
    $save($admin, 1, 'report');
    $check('cannot switch pairing on', (int) $params()['pairing'] === 0);

    $set(1, 'report', 0);
    $save($admin, 1, 'everything');
    $check('cannot raise it while the plugin is disabled either', $params()['allows'] !== 'everything');

    echo "Super User\n";
    $set(1, 'report');
    $check('sees the pairing string', str_contains($open($super), 'tc1:'));
    $super->post("?option=com_plugins&view=plugin&layout=edit&extension_id=$id", ['task' => 'plugin.cancel', 'jform' => ['extension_id' => $id]]);
    $save($super, 1, 'small');
    $check('changes what ThreadCare may do', $params()['allows'] === 'small');
    $save($super, 0, 'small');
    clearstatcache();
    $check('switches pairing off, and the secret goes', (int) $params()['pairing'] === 0 && !is_file($secretFile));
    $save($super, 1, 'small');
    $check('switches pairing on again', (int) $params()['pairing'] === 1);
} finally {
    $forgetUsers();
    $original = $db->real_escape_string($plugin['params']);
    $db->query("UPDATE {$p}extensions SET enabled = {$plugin['enabled']}, params = '$original', checked_out = NULL $where");
    if ($secretBefore === null) {
        @unlink($secretFile);
    } else {
        file_put_contents($secretFile, $secretBefore);
    }
}

exit($failed === 0 ? 0 : 1);
