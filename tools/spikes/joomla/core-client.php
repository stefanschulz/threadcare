<?php

// THROW-AWAY (spike 2): plays ThreadCare for one core update. Run inside a test site: php core-client.php <port>
declare(strict_types=1);

$base = 'http://localhost:' . (int) $argv[1];

/** @param array<string, string>|null $post */
function call(string $name, string $url, ?array $post = null): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300]);
    if ($post !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $t = microtime(true);
    $body = (string) curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_HTTP_CODE);
    $ms = (int) ((microtime(true) - $t) * 1000);
    $data = json_decode($body, true);
    if ($code !== 200 || !is_array($data) || isset($data['error']) || isset($data['fatal'])) {
        echo "$name FAILED: HTTP $code after $ms ms: " . substr($body, 0, 800) . "\n";
        exit(1);
    }

    return $data + ['wall' => $ms];
}

$p = call('prepare', "$base/index.php?tcspike=prepare&key=spike");
echo "prepare {$p['from']} -> {$p['to']}: {$p['wall']} ms, peak {$p['peakMB']} MB, package {$p['filesize']} bytes\n";

$extract = "$base/administrator/components/com_joomlaupdate/extract.php";
$post = ['password' => $p['password'], 'task' => 'startExtract'];
$steps = 0;
$slowest = 0;
$total = 0;
do {
    $r = call('extract', $extract, $post);
    $steps++;
    $slowest = max($slowest, $r['wall']);
    $total += $r['wall'];
    if (!$r['status']) {
        exit('extract error: ' . $r['message'] . "\n");
    }
    $post = ['password' => $p['password'], 'task' => 'stepExtract', 'instance' => $r['instance'] ?? ''];
} while (!$r['done']);
echo "extract: {$r['files']} files in $steps requests, $total ms, slowest $slowest ms\n";

$c = curl_init($extract);
curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => http_build_query(['password' => $p['password'], 'task' => 'finalizeUpdate'])]);
$body = (string) curl_exec($c);
echo 'finalizeUpdate: HTTP ' . curl_getinfo($c, CURLINFO_HTTP_CODE) . ' ' . substr($body, 0, 200) . "\n";

$f = call('finalise', "$base/index.php?tcspike=finalise&key=spike&from={$p['from']}&file=" . rawurlencode($p['filename']));
echo "finalise: ok=" . var_export($f['ok'], true) . " now {$f['version']}, {$f['wall']} ms, peak {$f['peakMB']} MB\n";
