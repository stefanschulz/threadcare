<?php

declare(strict_types=1);

namespace ThreadCare\Release;

/**
 * The signature of a release package (ECDSA P-384, SHA-384, in base64). The private key is made and kept by the maintainer,
 * neither on GitHub nor on a web server; the public one is part of ThreadCare. A package that ThreadCare fetches by itself is
 * used only with a signature that fits.
 */
final class Signature
{
    /** Where the public key is, once there is one (tools/signing-key.php). */
    public const string PUBLIC_KEY = __DIR__ . '/release-key.pem';

    public static function sign(string $data, string $privateKey, string $passphrase = ''): string
    {
        $key = openssl_pkey_get_private($privateKey, $passphrase);
        if ($key === false || !openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA384)) {
            throw new PackageException('The private key cannot be used. Is the passphrase right?');
        }

        return base64_encode($signature) . "\n";
    }

    /**
     * The SHA-256 of a package file whose signature file fits. The sum is of the very bytes that were checked, so that the
     * file cannot be exchanged between this check and its use.
     */
    public static function sumOf(string $file, string $signatureFile, string $publicKey): string
    {
        $data = (string) @file_get_contents($file);
        $signature = (string) @file_get_contents($signatureFile, false, null, 0, 1000);
        if ($signature === '') {
            throw new PackageException('The signature is missing: the file of the release whose name ends in .zip.sig.');
        }
        if (!self::fits($data, $signature, $publicKey)) {
            throw new PackageException('The signature does not fit this package. It was not used; nothing was changed.');
        }

        return hash('sha256', $data);
    }

    public static function fits(string $data, string $signature, string $publicKey): bool
    {
        $key = openssl_pkey_get_public($publicKey);
        $raw = base64_decode(trim($signature), true);

        return $key !== false && $raw !== false && $raw !== '' && openssl_verify($data, $raw, $key, OPENSSL_ALGO_SHA384) === 1;
    }
}
