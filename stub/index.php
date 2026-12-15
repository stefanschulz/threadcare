<?php

// The stub of ThreadCare: the one file of the web interface that stays when a release is replaced. It reads the pointer
// current.php in the home as text (not by include: opcache could keep an old one), serves the static files of the release that is
// active, and hands everything else to the front controller of that release. The installer writes the home's path into the line
// below; nothing else here changes. Written for old PHP so that it can say what is too old.
$home = '@HOME@';

if (PHP_VERSION_ID < 80400) {
    header('Content-Type: text/plain; charset=utf-8', true, 500);
    echo 'ThreadCare needs PHP 8.4 or newer (this is ' . PHP_VERSION . ").\n";
    exit;
}

$release = null;
$pointer = @file_get_contents($home . '/current.php');
if ($pointer !== false && strpos($pointer, "\n") !== false) {
    $data = json_decode(substr($pointer, strpos($pointer, "\n") + 1), true);
    if (is_array($data) && isset($data['release']) && is_string($data['release'])
        && preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/', $data['release']) === 1) {
        $release = $data['release'];
    }
}
$dir = $home . '/releases/' . $release;
if ($release === null || !is_file($dir . '/public/index.php')) {
    header('Content-Type: text/plain; charset=utf-8', true, 500);
    echo "ThreadCare has no release to start: the pointer or the release directory is missing in its home.\n";
    exit;
}

// the static files of the release: a whitelist of its public directory, nothing else is read from here
$base = rtrim(str_replace('\\', '/', dirname(isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/index.php')), '/');
$path = rawurldecode((string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH));
$name = strpos($path, $base . '/') === 0 ? substr($path, strlen($base) + 1) : '';
if ($name !== '' && preg_match('#^(app\.css|app\.js|favicon\.svg|fonts/[A-Za-z0-9._-]+)$#', $name) === 1 && is_file($dir . '/public/' . $name)) {
    $types = array('css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'woff2' => 'font/woff2', 'txt' => 'text/plain');
    $extension = pathinfo($name, PATHINFO_EXTENSION);
    $etag = '"' . $release . '-' . substr(md5($name), 0, 8) . '"';
    header('Content-Type: ' . (isset($types[$extension]) ? $types[$extension] : 'application/octet-stream'));
    header('ETag: ' . $etag);
    header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'no-cache'));
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && $_SERVER['HTTP_IF_NONE_MATCH'] === $etag) {
        http_response_code(304);
        exit;
    }
    readfile($dir . '/public/' . $name);
    exit;
}

define('THREADCARE_HOME', $home);
require $dir . '/public/index.php';
