<?php

// A gateway before a test site that gives up after some seconds with 504, as nginx or Apache before PHP-FPM do, while
// the site behind it goes on with the request. For slow-test.sh, in the tools container:
// TC_UPSTREAM=http://wordpress7 php -S 0.0.0.0:8080 tests/stack/gateway.php
declare(strict_types=1);

$method = (string) $_SERVER['REQUEST_METHOD'] ?: 'GET';
$uri = (string) $_SERVER['REQUEST_URI'];
$sent = [];
foreach (getallheaders() as $name => $value) {
    if (!in_array(strtolower($name), ['host', 'connection', 'content-length', 'expect'], true)) {
        $sent[] = "$name: $value";
    }
}
$received = [];
$curl = curl_init((getenv('TC_UPSTREAM') ?: 'http://wordpress7') . $uri);
curl_setopt_array($curl, [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => $sent,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT => (int) (getenv('TC_LIMIT') ?: 6),
    CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$received): int {
        $received[] = rtrim($line);

        return strlen($line);
    },
]);
if (!in_array($method, ['GET', 'HEAD'], true)) {
    curl_setopt($curl, CURLOPT_POSTFIELDS, (string) file_get_contents('php://input'));
}
$body = curl_exec($curl);
$status = is_string($body) ? (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 504;
// to the log of the container, where the test looks
file_put_contents('php://stderr', "gateway [$status] $method $uri\n");
http_response_code($status);
if (is_string($body)) {
    foreach ($received as $line) {
        if (preg_match('/^(content-type|location|set-cookie|cache-control):/i', $line) === 1) {
            header($line, false);
        }
    }
    echo $body;
}
