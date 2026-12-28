<?php

// One signed call to a paired test site, for update-test-joomla.sh. In the tools container:
// php update-probe.php <service> inventory|presence|status <job>|update <job> <kind> <id> <from> <to>|extract <password>
declare(strict_types=1);

use ThreadCare\Protocol\Call;
use ThreadCare\Protocol\Job;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Protocol\Signature;
use ThreadCare\Remote\JoomlaExtraction;
use ThreadCare\Remote\StreamTransport;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $service, $call] = $argv;
$pairing = Pairing::decode((string) file_get_contents(dirname(__DIR__, 2) . "/.cache/stack/$service.pairing"));
if ($call === 'extract') {
    (new JoomlaExtraction(new StreamTransport(90)))->run($pairing['url'], $argv[3]);
    echo "extracted\n";
    exit;
}
if (($via = getenv('TC_VIA')) !== false) {
    // through a gateway: the same path on another host
    $pairing['url'] = $via . substr($pairing['url'], strlen('http://' . parse_url($pairing['url'], PHP_URL_HOST)));
}
$body = match ($call) {
    'inventory' => '{"call":"inventory"}',
    'presence' => '{"call":"presence"}',
    'status' => Call::status($argv[3]),
    'update' => Call::update(new Job($argv[3], $argv[4], $argv[5], $argv[6], $argv[7])),
    default => throw new InvalidArgumentException("Unknown call ."),
};
if (getenv('TC_BACKEND') !== false) {
    $pairing['url'] = str_replace('/?threadcare=1', '/wp-admin/admin-ajax.php?action=threadcare', $pairing['url']);
}
$uri = parse_url($pairing['url'], PHP_URL_PATH) . '?' . parse_url($pairing['url'], PHP_URL_QUERY);
[$status, $answer] = (new StreamTransport(90))->post($pairing['url'], Signature::headers($pairing['secret'], 'POST', $uri, $body), $body);
echo "$status $answer\n";
