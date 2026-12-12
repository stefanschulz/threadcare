<?php

// Runs inside a Joomla test site: enables the connector with pairing on and prints the pairing string.
declare(strict_types=1);

require '/var/www/html/configuration.php';
require '/var/www/html/plugins/system/threadcare/shared/load.php';

$config = new JConfig();
$db = new mysqli($config->host, $config->user, $config->password, $config->db);
$db->query("UPDATE {$config->dbprefix}extensions SET enabled = 1, params = '{\"pairing\":1}' WHERE element = 'threadcare' AND folder = 'system'");

$secret = (new ThreadCare\Protocol\SecretFile('/var/www/html/plugins/system/threadcare/data/secret.php'))->readOrCreate();
echo ThreadCare\Protocol\Pairing::encode($argv[1], $secret), "\n";
