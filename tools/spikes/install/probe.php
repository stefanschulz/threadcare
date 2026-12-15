<?php

// A probe of a host for the layout of stage 4 (docs/PHASE4.md 2.2), for the owner to run where ThreadCare is to go: put it
// in the document root and open it, or run `php probe.php` in a shell. It changes nothing but a directory it makes and removes
// again, and it writes no secret. Remove it afterwards. Written for old PHP so that it can say what is too old.
if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}
function line($what, $value)
{
    echo str_pad($what, 46) . $value . "\n";
}
function yes($flag)
{
    return $flag ? 'yes' : 'NO';
}

line('PHP', PHP_VERSION . ' (' . PHP_SAPI . ', ' . PHP_OS . ')');
line('needs 8.4 or newer', yes(version_compare(PHP_VERSION, '8.4.0', '>=')));
foreach (array('json', 'mbstring', 'openssl', 'zlib', 'zip') as $extension) {
    line("extension $extension", extension_loaded($extension) ? 'yes' : ($extension === 'zip' ? 'no (not needed)' : 'NO'));
}
line('allow_url_fopen', yes(ini_get('allow_url_fopen')));
line('https streams', yes(in_array('https', stream_get_wrappers(), true)));
line('open_basedir', ini_get('open_basedir') === '' || ini_get('open_basedir') === false ? '(none)' : ini_get('open_basedir'));
line('upload_max_filesize / post_max_size', ini_get('upload_max_filesize') . ' / ' . ini_get('post_max_size'));
line('max_execution_time / memory_limit', ini_get('max_execution_time') . ' / ' . ini_get('memory_limit'));
line('opcache.enable', ini_get('opcache.enable') === false ? '(no opcache)' : ini_get('opcache.enable'));
line('opcache.validate_timestamps / revalidate_freq', ini_get('opcache.validate_timestamps') . ' / ' . ini_get('opcache.revalidate_freq'));
line('opcache_invalidate()', yes(function_exists('opcache_invalidate')));
line('disabled functions', ini_get('disable_functions') === '' ? '(none)' : ini_get('disable_functions'));

$here = __DIR__;
$parent = dirname($here);
line('this directory', $here);
line('parent is writable', yes(is_writable($parent)));
line('this directory is writable', yes(is_writable($here)));

// what the update does: make a directory, replace a read-only file by rename, read it again
$dir = $here . '/tc-probe-' . getmypid();
if (@mkdir($dir, 0700)) {
    file_put_contents($dir . '/current.php', 'one');
    chmod($dir . '/current.php', 0444);
    file_put_contents($dir . '/new', 'two');
    line('rename() over a read-only file', yes(@rename($dir . '/new', $dir . '/current.php') && file_get_contents($dir . '/current.php') === 'two'));
    mkdir($dir . '/a');
    line('rename() of a directory', yes(@rename($dir . '/a', $dir . '/b')));
    @chmod($dir . '/current.php', 0644);
    @unlink($dir . '/current.php');
    @rmdir($dir . '/b');
    @rmdir($dir);
} else {
    line('make a directory here', 'NO');
}
if (PHP_SAPI !== 'cli') {
    line('server software', isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : '(unknown)');
    line('document root', isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '(unknown)');
    line('https', yes(!empty($_SERVER['HTTPS'])));
}
