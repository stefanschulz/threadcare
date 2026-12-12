<?php

// Builds the installable archive of a connector: php tools/build-connector.php joomla
declare(strict_types=1);

if (($argv[1] ?? '') !== 'joomla') {
    fwrite(STDERR, "usage: php tools/build-connector.php joomla\n");
    exit(2);
}
$root = dirname(__DIR__);
$source = "$root/satellites/joomla/plg_system_threadcare";
preg_match('#<version>([^<]+)</version>#', (string) file_get_contents("$source/threadcare.xml"), $match);
@mkdir("$root/dist");
$target = "$root/dist/plg_system_threadcare-{$match[1]}.zip";
@unlink($target);

$zip = new PharData($target);
foreach (['' => $source, 'shared/' => "$root/satellites/shared"] as $prefix => $directory) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $zip->addFile($file->getPathname(), $prefix . str_replace('\\', '/', substr($file->getPathname(), strlen($directory) + 1)));
    }
}
echo "$target\n";
