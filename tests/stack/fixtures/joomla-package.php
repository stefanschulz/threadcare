<?php

// For package-test-joomla.sh, inside a Joomla test site: "build" writes /tmp/tcbundle.zip, a package of a component and a
// plugin; "id" prints the number of the installed package, nothing if it is not there.
declare(strict_types=1);

if (($argv[1] ?? '') === 'id') {
    require '/var/www/html/configuration.php';
    $config = new JConfig();
    $db = new mysqli($config->host, $config->user, $config->password, $config->db);
    $row = $db->query("SELECT extension_id FROM {$config->dbprefix}extensions WHERE element = 'pkg_tcbundle'")->fetch_row();
    echo $row[0] ?? '';
    exit;
}

$zip = static function (string $file, array $files): void {
    @unlink($file);
    $archive = new PharData($file);
    foreach ($files as $name => $content) {
        $archive->addFromString($name, $content);
    }
    unset($archive);
};
$head = '<?xml version="1.0" encoding="utf-8"?>';
$zip('/tmp/tcbundle-com.zip', [
    'tcbundle.xml' => "$head<extension type=\"component\" method=\"upgrade\"><name>com_tcbundle</name><version>1.0.0</version>"
        . '<administration><files folder="admin"><filename>tcbundle.php</filename></files></administration></extension>',
    'admin/tcbundle.php' => "<?php\n\\defined('_JEXEC') or die;\n",
]);
$zip('/tmp/tcbundle-plg.zip', [
    'tcbundle.xml' => "$head<extension type=\"plugin\" group=\"content\" method=\"upgrade\"><name>plg_content_tcbundle</name>"
        . '<version>1.0.0</version><files><filename plugin="tcbundle">tcbundle.php</filename></files></extension>',
    'tcbundle.php' => "<?php\n\\defined('_JEXEC') or die;\n",
]);
$zip('/tmp/tcbundle.zip', [
    'pkg_tcbundle.xml' => "$head<extension type=\"package\" method=\"upgrade\"><name>pkg_tcbundle</name><packagename>tcbundle</packagename>"
        . '<version>1.0.0</version><files><file type="component" id="com_tcbundle">com.zip</file>'
        . '<file type="plugin" id="tcbundle" group="content">plg.zip</file></files></extension>',
    'com.zip' => file_get_contents('/tmp/tcbundle-com.zip'),
    'plg.zip' => file_get_contents('/tmp/tcbundle-plg.zip'),
]);
