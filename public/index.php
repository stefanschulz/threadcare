<?php

/**
 * The only entry point of the web interface. Point the document root of the web server at this directory; everything else of
 * ThreadCare then cannot be fetched at all. So far it only says that nothing is built.
 */
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

if (PHP_VERSION_ID < 80400) {
    http_response_code(500);
    echo 'ThreadCare needs PHP 8.4 or newer (this is ' . PHP_VERSION . ").\n";
    exit;
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    echo "Dependencies are missing: run \"composer install\".\n";
    exit;
}
require $autoload;

echo 'ThreadCare ' . ThreadCare\Core\Version::CURRENT . ": the web interface is not built yet.\n";
