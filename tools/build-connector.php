<?php

// Builds the installable archive of a connector: php tools/build-connector.php joomla
declare(strict_types=1);

$system = $argv[1] ?? '';
if ($system !== 'joomla' && $system !== 'wordpress') {
    fwrite(STDERR, "usage: php tools/build-connector.php joomla|wordpress\n");
    exit(2);
}
$root = dirname(__DIR__);
if ($system === 'joomla') {
    $source = "$root/satellites/joomla/plg_system_threadcare";
    preg_match('#<version>([^<]+)</version>#', (string) file_get_contents("$source/threadcare.xml"), $match);
    [$name, $folder] = ["threadcare-connector-joomla-{$match[1]}", ''];
} else {
    // WordPress wants the plugin in a directory of its own inside the archive
    $source = "$root/satellites/wordpress/threadcare-connector";
    preg_match('#^ \* Version: (\S+)#m', (string) file_get_contents("$source/threadcare-connector.php"), $match);
    [$name, $folder] = ["threadcare-connector-wordpress-{$match[1]}", 'threadcare-connector/'];
}
@mkdir("$root/dist");
$target = "$root/dist/$name.zip";
@unlink($target);

$zip = new PharData($target);
foreach (['' => $source, 'shared/' => "$root/satellites/shared"] as $prefix => $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $zip->addFile($file->getPathname(), $folder . $prefix . str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1)));
    }
}
echo "$target\n";
