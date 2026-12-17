<?php

/**
 * The only entry point of the web interface. Point the document root of the web server at this directory; everything else of
 * ThreadCare then cannot be fetched at all. The cron address and the web interface
 * start here. In an installation from a release the document root holds the stub instead (stub/index.php), which defines
 * THREADCARE_HOME and then starts this file of the active release.
 */
declare(strict_types=1);

header('Content-Type: text/plain; charset=utf-8');

if (PHP_VERSION_ID < 80400) {
    http_response_code(500);
    echo 'ThreadCare needs PHP 8.4 or newer (this is ' . PHP_VERSION . ").\n";
    exit;
}

// a release in a home is started by the stub and by nothing else: asked for by its own address it would be a second ThreadCare
if (!defined('THREADCARE_HOME') && basename(dirname(__DIR__, 2)) === 'releases' && is_file(dirname(__DIR__, 3) . '/current.php')) {
    http_response_code(404);
    echo "Not found.\n";
    exit;
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    http_response_code(500);
    echo "Dependencies are missing: run \"composer install\".\n";
    exit;
}
require $autoload;

$data = getenv('THREADCARE_DATA') ?: ThreadCare\Release\Home::base(dirname(__DIR__)) . '/data';
$refusal = ThreadCare\Release\DataVersion::guard($data);
if ($refusal !== null) {
    http_response_code(500);
    echo $refusal, "\n";
    exit;
}
try {
    (new ThreadCare\Web\FrontController($data))->handle(ThreadCare\Web\Request::fromGlobals())->send();
} catch (Throwable $e) {
    // an unreadable file must close the door, not open it; the message stays in the log of the server
    error_log('ThreadCare: ' . $e);
    http_response_code(500);
    echo "Something went wrong. The log of the web server says what.\n";
}
