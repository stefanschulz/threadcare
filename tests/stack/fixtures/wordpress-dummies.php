<?php

// For the update test, inside a WordPress test site, as www-data: makes a plugin, a theme and a translation that have
// updates, anew on every run. A must-use plugin offers them, with packages from /tmp.
declare(strict_types=1);

$content = '/var/www/html/wp-content';
$zip = static function (string $file, string $folder, array $files): void {
    @unlink($file);
    $archive = new ZipArchive();
    $archive->open($file, ZipArchive::CREATE);
    foreach ($files as $name => $text) {
        $archive->addFromString($folder === '' ? $name : "$folder/$name", $text);
    }
    $archive->close();
};
$put = static function (string $directory, array $files): void {
    if (!is_dir($directory)) {
        mkdir($directory, 0755, true);
    }
    foreach ($files as $name => $text) {
        file_put_contents("$directory/$name", $text);
    }
};

foreach (['tcpatch' => '1.0.1', 'tcminor' => '1.1.0', 'tcmajor' => '2.0.0', 'tcbroken' => '1.0.1'] as $name => $offered) {
    $files = static fn (string $version): array => ["$name.php" => "<?php\n/*\nPlugin Name: $name\nVersion: $version\n*/\n"];
    $put("$content/plugins/$name", $files('1.0.0'));
    if ($name !== 'tcbroken') {
        $zip("/tmp/$name.zip", $name, $files($offered));
    }
}
// its new version takes the pages of the site down, but not the connector in the backend
$fatal = static fn (string $version): string => "<?php\n/*\nPlugin Name: tcfatal\nVersion: $version\n*/\n"
    . ($version === '1.0.0' ? '' : "if (!wp_doing_ajax() && !(defined('WP_CLI') && WP_CLI)) {\n    tc_there_is_no_such_function();\n}\n");
$put("$content/plugins/tcfatal", ['tcfatal.php' => $fatal('1.0.0')]);
$zip('/tmp/tcfatal.zip', 'tcfatal', ['tcfatal.php' => $fatal('1.0.1')]);
$theme = static fn (string $version): array => ['style.css' => "/*\nTheme Name: tctheme\nVersion: $version\n*/\n", 'index.php' => "<?php\n"];
$put("$content/themes/tctheme", $theme('1.0.0'));
$zip('/tmp/tctheme.zip', 'tctheme', $theme('1.0.1'));

@unlink("$content/languages/plugins/tcpatch-de_DE.po");
@unlink("$content/languages/plugins/tcpatch-de_DE.mo");
$po = "msgid \"\"\nmsgstr \"\"\n\"PO-Revision-Date: 2030-01-01 00:00:00+0000\\n\"\n";
$zip('/tmp/tclanguage.zip', '', ['tcpatch-de_DE.po' => $po, 'tcpatch-de_DE.mo' => pack('V7', 0x950412de, 0, 0, 28, 28, 0, 28)]);

$put("$content/mu-plugins", ['tc-dummies.php' => <<<'PHP'
<?php
// Test fixture of ThreadCare: offers updates for its own dummies.
add_filter('site_transient_update_plugins', static function ($offers) {
    if (!is_object($offers)) {
        return $offers;
    }
    foreach (['tcpatch' => '1.0.1', 'tcminor' => '1.1.0', 'tcmajor' => '2.0.0', 'tcbroken' => '1.0.1', 'tcfatal' => '1.0.1'] as $name => $version) {
        $file = WP_PLUGIN_DIR . "/$name/$name.php";
        if (is_file($file) && strpos((string) file_get_contents($file), "Version: $version") === false) {
            $offers->response["$name/$name.php"] = (object) [
                'slug' => $name, 'plugin' => "$name/$name.php", 'new_version' => $version, 'package' => "/tmp/$name.zip",
            ];
        }
    }
    if (!is_file(WP_LANG_DIR . '/plugins/tcpatch-de_DE.mo')) {
        $offers->translations = array_merge($offers->translations ?? [], [[
            'type' => 'plugin', 'slug' => 'tcpatch', 'language' => 'de_DE', 'version' => '1.0.0',
            'updated' => '2030-01-01 00:00:00', 'package' => '/tmp/tclanguage.zip', 'autoupdate' => true,
        ]]);
    }

    return $offers;
});
add_filter('site_transient_update_themes', static function ($offers) {
    $style = WP_CONTENT_DIR . '/themes/tctheme/style.css';
    if (is_object($offers) && is_file($style) && strpos((string) file_get_contents($style), 'Version: 1.0.1') === false) {
        $offers->response['tctheme'] = ['theme' => 'tctheme', 'new_version' => '1.0.1', 'package' => '/tmp/tctheme.zip', 'url' => ''];
    }

    return $offers;
});
PHP]);
