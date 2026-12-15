<?php

// Spike of stage 4, work package 1 (docs/PHASE4.md): what the release package and the layout need, found out with throw-away
// code. Run it in the tools container: php tools/spikes/install/package.php
//
//  1. the reference PHP has no ZIP extension, so the installer must read a ZIP itself (inflate comes from zlib)
//  2. a ZIP behind a PHP stub: only works with the offsets shifted by the length of the stub
//  3. what packing and unpacking cost for the files of ThreadCare
//  4. the pointer: replaced by rename(), also over a read-only file, and read as text
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$work = sys_get_temp_dir() . '/tc-spike-install-' . getmypid();
mkdir($work);
function say(string $what, string $result): void
{
    echo str_pad($what, 62) . $result . "\n";
}

say('1. extension zip', extension_loaded('zip') ? 'present' : 'ABSENT');
say('   extension zlib (inflate)', extension_loaded('zlib') ? 'present' : 'ABSENT');
say('   extension phar', extension_loaded('phar') ? 'present' : 'absent');

// the files of a release: the program without tests, docs and the stack
$files = [];
$skip = '#^(tests|docs|tools|\.[a-z]|data|dist|vendor/(bin|phpunit|phpstan|php-parallel-lint|sebastian|myclabs|nikic|phar-io|theseer|staabm|ondrejmahart|clue|composer/(?!autoload|ClassLoader|installed|platform))|\.cache)#';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if ($file->isFile() && preg_match($skip, $name) !== 1) {
        $files[$name] = $file->getPathname();
    }
}
ksort($files);

/** @return array{string, int} the bytes of the ZIP as written for a start at $base, and the count */
function build(array $files, int $base): array
{
    $local = '';
    $central = '';
    foreach ($files as $name => $path) {
        $data = (string) file_get_contents($path);
        $packed = (string) gzdeflate($data, 9);
        $offset = $base + strlen($local);
        $head = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0x21, crc32($data), strlen($packed), strlen($data), strlen($name), 0);
        $local .= $head . $name . $packed;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 3 << 8 | 20, 20, 0, 8, 0, 0x21, crc32($data), strlen($packed), strlen($data), strlen($name), 0, 0, 0, 0, 0100644 << 16, $offset) . $name;
    }
    $end = pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), $base + strlen($local), 0);

    return [$local . $central . $end, count($files)];
}

/** @return array<string, string> name => contents; reads the central directory at the end, as a ZIP says */
function read(string $path): array
{
    $bytes = (string) file_get_contents($path);
    $at = strrpos($bytes, pack('V', 0x06054b50));
    $end = unpack('vdisk/vdisk2/vcount/vcount2/Vsize/Voffset', substr($bytes, $at + 4, 16));
    $out = [];
    $p = $end['offset'];
    for ($i = 0; $i < $end['count']; $i++) {
        $c = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/vint/Vext/Voffset', substr($bytes, $p, 46));
        $name = substr($bytes, $p + 46, $c['nlen']);
        $l = unpack('vnlen/velen', substr($bytes, $c['offset'] + 26, 4));
        $data = substr($bytes, $c['offset'] + 30 + $l['nlen'] + $l['elen'], $c['csize']);
        $text = $c['method'] === 8 ? gzinflate($data) : $data;
        if ($text === false || crc32($text) !== $c['crc']) {
            throw new RuntimeException("damaged: $name");
        }
        $out[$name] = $text;
        $p += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
    }

    return $out;
}

$t = microtime(true);
[$plain, $count] = build($files, 0);
$buildTime = microtime(true) - $t;
$raw = array_sum(array_map('filesize', $files));
say('3. files / raw size / ZIP size', $count . ' / ' . round($raw / 1e6, 2) . ' MB / ' . round(strlen($plain) / 1e6, 2) . ' MB');
say('   packing (pure PHP, level 9)', round($buildTime, 2) . ' s');
file_put_contents("$work/plain.zip", $plain);
say('   unzip -t of the plain ZIP', trim((string) shell_exec("unzip -tq $work/plain.zip 2>&1 | tail -1")));

// 2. behind a stub: the stub has a fixed length, the offsets are written for it
$stub = "<?php\n// ThreadCare installer: a PHP file with a ZIP behind it\nif (PHP_SAPI === 'cli') { echo \"stub\\n\"; }\n__halt_compiler();";
$stub = str_pad($stub, 512, "\n");
[$shifted] = build($files, strlen($stub));
file_put_contents("$work/installer.php", $stub . $shifted);
file_put_contents("$work/naive.php", $stub . $plain);
say('2. unzip -t, stub and ZIP just put together', trim((string) shell_exec("unzip -tq $work/naive.php 2>&1 | head -2 | tr '\\n' ' '")));
say('   unzip -t, offsets shifted by the stub', trim((string) shell_exec("unzip -tq $work/installer.php 2>&1 | tail -1")));
say('   running the stub as PHP stops at the ZIP', trim((string) shell_exec("php $work/installer.php 2>&1 | head -1")));
try {
    read("$work/naive.php");
    $naive = 'read (by luck)';
} catch (Throwable $e) {
    $naive = 'cannot be read: ' . $e::class;
}
say('   own reader, not shifted', $naive);
$t = microtime(true);
$mem = memory_get_peak_usage();
$read = read("$work/installer.php");
$readTime = microtime(true) - $t;
$same = 0;
foreach ($files as $name => $path) {
    $same += ($read[$name] ?? null) === file_get_contents($path) ? 1 : 0;
}
say('   own reader, shifted: entries equal to the files', $same . ' of ' . $count);
say('   reading and inflating all (time, peak memory)', round($readTime, 2) . ' s, ' . round((memory_get_peak_usage() - $mem) / 1e6, 1) . ' MB over the start');
$t = microtime(true);
foreach ($read as $name => $text) {
    $target = "$work/release/$name";
    is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
    file_put_contents($target, $text);
}
say('   writing them to disk', round(microtime(true) - $t, 2) . ' s');

// 4. the pointer
$pointer = "$work/current.php";
$write = static function (string $release) use ($pointer): void {
    $tmp = $pointer . '.' . getmypid();
    file_put_contents($tmp, "<?php http_response_code(404); exit; ?>\n" . json_encode(['release' => $release, 'path' => "/x/releases/$release"]));
    chmod($tmp, 0444);
    rename($tmp, $pointer);
};
$write('0.1.0');
$write('0.1.1');
$text = (string) file_get_contents($pointer);
$json = json_decode(substr($text, (int) strpos($text, "\n") + 1), true);
say('4. pointer replaced by rename() over a read-only one', is_array($json) && $json['release'] === '0.1.1' ? 'ok, reads 0.1.1' : 'FAILED');
say('   the pointer as a web request would see it', trim((string) shell_exec("php -r 'ob_start(); include \"$pointer\"; echo ob_get_clean();' 2>&1 | head -1")) ?: 'ends at once (404 and exit)');

shell_exec('rm -rf ' . escapeshellarg($work));
