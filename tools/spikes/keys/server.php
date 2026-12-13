<?php
// THROW-AWAY (spike 4). A vendor's update server: announces freely, hands out the package only for the key "good".
declare(strict_types=1);

$what = (string) ($_GET['what'] ?? '');
$key = (string) ($_GET['dlid'] ?? $_GET['key'] ?? '');
$element = preg_replace('/[^a-z]/', '', (string) ($_GET['element'] ?? ''));
$self = 'http://' . $_SERVER['HTTP_HOST'] . strtok($_SERVER['REQUEST_URI'], '?');
file_put_contents(__DIR__ . '/requests.log', "$what $element key=" . ($key === '' ? '-' : $key) . "\n", FILE_APPEND);

if ($what === 'xml') {
    header('Content-Type: text/xml');
    echo "<updates><update><name>$element</name><element>$element</element><type>plugin</type><folder>content</folder><client>site</client>"
        . "<version>1.1.0</version><downloads><downloadurl type=\"full\" format=\"zip\">$self?what=zip&amp;element=$element</downloadurl></downloads>"
        . '<targetplatform name="joomla" version="[456]\..*"/></update></updates>';
} elseif ($what === 'zip' && $key === 'good') {
    header('Content-Type: application/zip');
    // without a name, Joomla takes it from the address ("server.php?...") and cannot unpack
    header("Content-Disposition: attachment; filename=$element-1.1.0.zip");
    readfile(__DIR__ . "/$element-1.1.0.zip");
} else {
    http_response_code(403);
    echo 'no valid download key';
}
