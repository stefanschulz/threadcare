<?php

// THROW-AWAY (spike 2). Run inside a Joomla test site: php make-dummy.php <port>
// Makes a dummy plugin 1.0.0 (in /tmp/dummy) and an update server in the site's web root that offers 1.1.0.
declare(strict_types=1);

$port = (int) $argv[1];
$url = "http://localhost:$port/spike-updates";
$web = '/var/www/html/spike-updates';
@mkdir($web);
@mkdir('/tmp/dummy');

$manifest = static fn (string $v): string => <<<XML
<?xml version="1.0" encoding="utf-8"?>
<extension type="plugin" group="content" method="upgrade">
    <name>plg_content_tcdummy</name>
    <version>$v</version>
    <files><filename plugin="tcdummy">tcdummy.php</filename></files>
    <updateservers><server type="extension" name="tcdummy">$url/dummy.xml</server></updateservers>
</extension>
XML;

file_put_contents('/tmp/dummy/tcdummy.xml', $manifest('1.0.0'));
file_put_contents('/tmp/dummy/tcdummy.php', "<?php\n\\defined('_JEXEC') or die;\n");

@unlink("$web/dummy-1.1.0.zip");
$zip = new PharData("$web/dummy-1.1.0.zip");
$zip->addFromString('tcdummy.xml', $manifest('1.1.0'));
$zip->addFromString('tcdummy.php', "<?php\n\\defined('_JEXEC') or die;\n");
unset($zip);

file_put_contents("$web/dummy.xml", <<<XML
<?xml version="1.0" encoding="utf-8"?>
<updates><update>
    <name>plg_content_tcdummy</name><element>tcdummy</element><type>plugin</type><folder>content</folder><client>site</client>
    <version>1.1.0</version>
    <downloads><downloadurl type="full" format="zip">$url/dummy-1.1.0.zip</downloadurl></downloads>
    <targetplatform name="joomla" version="[456]\..*"/>
</update></updates>
XML);

// the command line installer of Joomla takes archives only
foreach (['plugin' => '/tmp/spike/plugin', 'dummy' => '/tmp/dummy'] as $name => $dir) {
    @unlink("/tmp/tc-$name.zip");
    $archive = new PharData("/tmp/tc-$name.zip");
    $archive->buildFromDirectory($dir);
    unset($archive);
}
