<?php

/**
 * The only entry point of the web interface. Point the document root of the web server at this directory; everything else of
 * ThreadCare then cannot be fetched at all. The cron address and the web interface
 * start here.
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

$data = getenv('THREADCARE_DATA') ?: dirname(__DIR__) . '/data';
try {
    (new ThreadCare\Web\FrontController($data))->handle(ThreadCare\Web\Request::fromGlobals())->send();
} catch (Throwable $e) {
    // an unreadable file must close the door, not open it; the message stays in the log of the server
    error_log('ThreadCare: ' . $e);
    http_response_code(500);
    echo "Something went wrong. The log of the web server says what.\n";
}
