<?php

// Makes the key pair that releases are signed with: php tools/signing-key.php <file for the private key, outside the repository>
// The passphrase is read from the input. The public key goes to src/Release/release-key.pem and is committed.
declare(strict_types=1);

require __DIR__ . '/../src/Release/Signature.php';
require __DIR__ . '/lib-passphrase.php';

use ThreadCare\Release\Signature;

$target = $argv[1] ?? '';
$root = str_replace('\\', '/', dirname(__DIR__));
$folder = $target === '' ? false : realpath(dirname($target));
if ($folder === false || str_starts_with(str_replace('\\', '/', $folder) . '/', "$root/")) {
    fwrite(STDERR, "usage: php tools/signing-key.php <file for the private key>\nIts folder must exist and must not be inside the repository.\n");
    exit(2);
}
if (file_exists($target) || file_exists(Signature::PUBLIC_KEY)) {
    fwrite(STDERR, "There is a key already; nothing was overwritten.\n");
    exit(1);
}
$passphrase = passphrase('New passphrase');
if (strlen($passphrase) < 12) {
    fwrite(STDERR, "At least 12 characters.\n");
    exit(1);
}
// it is not seen while typed: a slip would lock the key for good
if (stream_isatty(STDIN) && passphrase('Once more') !== $passphrase) {
    fwrite(STDERR, "The two are not the same.\n");
    exit(1);
}
// PHP on Windows wants a configuration file for OpenSSL, however little is in it
$config = tempnam(sys_get_temp_dir(), 'tc');
file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
$options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config];
$key = openssl_pkey_new($options);
$exported = $key !== false && openssl_pkey_export($key, $private, $passphrase, $options);
unlink($config);
if (!$exported) {
    fwrite(STDERR, 'OpenSSL made no key: ' . openssl_error_string() . "\n");
    exit(1);
}
file_put_contents($target, $private);
chmod($target, 0600);
file_put_contents(Signature::PUBLIC_KEY, openssl_pkey_get_details($key)['key']);
echo "Private key: $target\nPublic key: src/Release/release-key.pem - commit it.\n";
echo "Keep a copy of the private key and the passphrase somewhere safe. Without them, no release can be signed for this public key.\n";
