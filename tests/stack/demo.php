<?php

// Fills the development instance with sites in every state, to look at the web interface. Run by demo.sh. It writes the
// sites with the ids below and leaves the account and other sites alone.
declare(strict_types=1);

use ThreadCare\Mail\MailSettings;
use ThreadCare\Mail\Notifier;
use ThreadCare\Protocol\Component;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Remote\Checker;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Site\Reading;
use ThreadCare\Site\Site;
use ThreadCare\Site\SiteState;
use ThreadCare\Site\SiteStore;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$data = getenv('THREADCARE_DATA') ?: exit("THREADCARE_DATA is not set.\n");
$store = new SiteStore($data);
$checker = new Checker($store, new StreamTransport(30));
$now = time();

$pairing = static function (string $service): array {
    $file = dirname(__DIR__, 2) . "/.cache/stack/$service.pairing";
    if (!is_file($file)) {
        exit("$service is not paired: run tests/stack/seed-*.sh and pair-*.sh first.\n");
    }

    return Pairing::decode((string) file_get_contents($file));
};
$add = static function (string $id, string $name, string $url, string $secret) use ($store): Site {
    $store->remove($id);
    $site = new Site($id, $name, $url, $secret);
    $store->save($site);

    return $site;
};

// the test sites of the stack, really read
$real = [
    'joomla5' => 'Bakery Sample (Joomla 5)',
    'joomla6' => 'Choir Sample (Joomla 6)',
    'joomlafloor' => 'Old Club Sample (Joomla 5, PHP 8.1)',
    'wordpress7' => 'Studio Sample (WordPress 7)',
    'wordpress6' => 'Garden Sample (WordPress 6)',
    'wordpressfloor' => 'Very Old Blog Sample (WordPress 6.0)',
];
foreach ($real as $service => $name) {
    $p = $pairing($service);
    $checker->check($add("demo-$service", $name, $p['url'], $p['secret']), $now);
}

// what the test sites cannot show: made up
$madeUp = static fn (array $components, array $problems = []): Inventory => new Inventory(
    '0.1.0',
    'joomla',
    '5.4.12',
    '8.3.0',
    268435456,
    60,
    array_values([new Component('core', 'joomla', 'Joomla', '5.4.12', null, true), ...$components]),
    time(),
    array_values($problems),
);
$nowhere = 'https://nowhere.invalid/index.php?threadcare=1';
$secret = str_repeat('d', 64);

$add('demo-current', 'Museum Sample (all up to date)', $nowhere, $secret);
$store->saveReading('demo-current', new Reading($now, null, '', $now, $madeUp([
    new Component('extension', 'plugin:system:example:0', 'Example Gallery', '3.2.0', null, true),
])));

$add('demo-incomplete', 'Library Sample (update check incomplete)', $nowhere, $secret);
$store->saveReading('demo-incomplete', new Reading($now, null, '', $now, $madeUp(
    [new Component('extension', 'component:com_shop:0', 'Example Shop with a rather long name, Professional Edition', '2025.11', '2026.02', true)],
    ['The update server of "Example Shop" did not answer.'],
)));

$add('demo-down', 'Hotel Sample (does not answer)', $nowhere, $secret);
$store->saveReading('demo-down', new Reading($now, SiteState::Unreachable, 'No answer: the name could not be resolved.', $now - 26 * 3600, $madeUp([
    new Component('extension', 'component:com_forms:0', 'Example Forms', '4.1.0', '4.1.3', true),
])));

$p = $pairing('joomla6');
$checker->check($add('demo-refused', 'Theatre Sample (refuses)', $p['url'], str_repeat('e', 64)), $now);

$p = $pairing('joomla5');
$add('demo-stale', 'Archive Sample (not read for days)', $p['url'], $p['secret']);
$old = $store->reading('demo-joomla5');
$store->saveReading('demo-stale', new Reading($now - 3 * 86400, null, '', $now - 3 * 86400, $old->inventory));

$add('demo-new', 'New Sample (never read)', $nowhere, $secret);

// mails end up in Mailpit
if (MailSettings::load($data) === null) {
    (new MailSettings('you@example.org', 'threadcare@example.org', 'smtp', 'mailpit', 1025, 'none'))->save($data);
}
$settings = MailSettings::load($data);
if ($settings !== null && $settings->host === 'mailpit') {
    $notifier = new Notifier($data, $store, Notifier::mailer(...));
    Notifier::mailer($settings, 10)->send(...$notifier->summary($now));
}

foreach ($store->all() as $site) {
    echo str_pad($site->id, 22), $store->reading($site->id)->state($now)->value, "\n";
}
