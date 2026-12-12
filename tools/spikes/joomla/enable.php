<?php

// THROW-AWAY (spike 2): enables the spike plugin in a test site.
require '/var/www/html/configuration.php';
$c = new JConfig();
$db = new mysqli($c->host, $c->user, $c->password, $c->db);
$db->query("UPDATE {$c->dbprefix}extensions SET enabled = 1 WHERE element = 'tcspike'");
echo "enabled: {$db->affected_rows}\n";
