<?php

// THROW-AWAY (stage 8, package 1). Usage: fetch.php <directory> <assigner> [pages]
// Keeps the entries of one issuer from the European Vulnerability Database in <directory>/<assigner>.json.
declare(strict_types=1);

[, $directory, $assigner] = $argv;
$limit = (int) ($argv[3] ?? 100);
$items = [];
$total = 0;
for ($page = 0; $page < $limit; $page++) {
    $url = 'https://euvdservices.enisa.europa.eu/api/search?assigner=' . rawurlencode($assigner) . "&size=100&page=$page";
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 90, 'header' => "User-Agent: research\r\n", 'ignore_errors' => true]]));
    $answer = json_decode((string) $body, true);
    if (!is_array($answer) || !isset($answer['items'])) {
        echo "page $page: ", $http_response_header[0] ?? 'no answer', "\n";
        break;
    }
    $total = (int) ($answer['total'] ?? 0);
    if ($answer['items'] === []) {
        break;
    }
    array_push($items, ...$answer['items']);
    if (count($items) >= $total) {
        break;
    }
    sleep(2);
}
file_put_contents("$directory/$assigner.json", json_encode($items));
echo "$assigner: ", count($items), " of $total kept\n";
