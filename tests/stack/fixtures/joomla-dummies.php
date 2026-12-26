<?php

// For the update test, inside a Joomla test site: php joomla-dummies.php <port>
// Makes extensions 1.0.0 (to install from /tmp) and an update server in the web root that offers newer ones.
declare(strict_types=1);

$url = 'http://localhost:' . (int) $argv[1] . '/tc-test';
$web = '/var/www/html/tc-test';
@mkdir($web);

$zip = static function (string $file, array $files): void {
    @unlink($file);
    $archive = new PharData($file);
    foreach ($files as $name => $content) {
        $archive->addFromString($name, $content);
    }
    unset($archive);
};

// name => [type, offered version, whether the package is there]
$dummies = [
    'tcpatch' => ['plugin', '1.0.1', true],
    'tcmajor' => ['plugin', '2.0.0', true],
    'tcbroken' => ['plugin', '1.0.1', false],
    'tctemplate' => ['template', '1.0.1', true],
    // takes a download key, as a paid extension does
    'tckey' => ['plugin', '1.0.1', true],
];
foreach ($dummies as $name => [$type, $offered, $there]) {
    $files = static function (string $version) use ($name, $type, $url): array {
        $head = '<?xml version="1.0" encoding="utf-8"?>';
        $server = "<updateservers><server type=\"extension\" name=\"$name\">$url/$name.xml</server></updateservers>";
        if ($type === 'template') {
            return [
                'templateDetails.xml' => "$head<extension type=\"template\" client=\"site\" method=\"upgrade\"><name>$name</name>"
                    . "<version>$version</version><files><filename>templateDetails.xml</filename><filename>index.php</filename></files>$server</extension>",
                'index.php' => "<?php\n\\defined('_JEXEC') or die;\n",
            ];
        }

        $dlid = $name === 'tckey' ? '<dlid prefix="dlid=" suffix=""/>' : '';

        return [
            "$name.xml" => "$head<extension type=\"plugin\" group=\"content\" method=\"upgrade\"><name>plg_content_$name</name>"
                . "<version>$version</version><files><filename plugin=\"$name\">$name.php</filename></files>$dlid$server</extension>",
            "$name.php" => "<?php\n\\defined('_JEXEC') or die;\n",
        ];
    };
    $zip("/tmp/$name.zip", $files('1.0.0'));
    @unlink("$web/$name-$offered.zip");
    if ($there) {
        $zip("$web/$name-$offered.zip", $files($offered));
    }
    $folder = $type === 'plugin' ? '<folder>content</folder>' : '';
    file_put_contents("$web/$name.xml", "<updates><update><name>$name</name><element>$name</element><type>$type</type>$folder<client>site</client>"
        . "<version>$offered</version><downloads><downloadurl type=\"full\" format=\"zip\">$url/$name-$offered.zip</downloadurl></downloads>"
        . '<targetplatform name="joomla" version="[456]\..*"/></update></updates>');
}
