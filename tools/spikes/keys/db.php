<?php
// THROW-AWAY (spike 4). In a Joomla test site: php db.php key <element> <key> | uid <element> | version <element> | enable <element>
require '/var/www/html/configuration.php';
$c = new JConfig();
$db = new mysqli($c->host, $c->user, $c->password, $c->db);
$p = $c->dbprefix;
[, $task, $element] = $argv;
$value = static fn (string $sql): string => (string) ($db->query($sql)->fetch_row()[0] ?? '');
$e = $db->real_escape_string($element);

echo match ($task) {
    // what the backend does when a key is entered for an update site
    'key' => $db->query("UPDATE {$p}update_sites SET extra_query = '" . ($argv[3] === '' ? '' : 'dlid=' . $db->real_escape_string($argv[3])) . "' WHERE name = '$e'") ? 'ok' : 'failed',
    'uid' => $value("SELECT update_id FROM {$p}updates WHERE element = '$e'"),
    'version' => json_decode($value("SELECT manifest_cache FROM {$p}extensions WHERE element = '$e'"))->version ?? '?',
    'disable' => $db->query("UPDATE {$p}extensions SET enabled = 0 WHERE element = '$e'") ? 'ok' : 'failed',
    'enable' => $db->query("UPDATE {$p}extensions SET enabled = 1 WHERE element = '$e'") ? 'ok' : 'failed',
};
