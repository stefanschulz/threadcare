<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Release;

use PHPUnit\Framework\TestCase;
use ThreadCare\Release\Fetch;
use ThreadCare\Release\PackageException;
use ThreadCare\Release\Signature;

final class FetchTest extends TestCase
{
    private string $target;

    protected function setUp(): void
    {
        $this->target = sys_get_temp_dir() . '/tc-fetch-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        @unlink($this->target);
    }

    public function testWritesAPackageWhoseSignatureFits(): void
    {
        [$private, $public] = self::key();
        $files = self::files('the package', Signature::sign('the package', $private));

        $sum = (new Fetch($public, static fn (string $url): string => $files[basename($url)]))->package('1.3.0', $this->target);

        self::assertSame('the package', file_get_contents($this->target));
        self::assertSame(hash('sha256', 'the package'), $sum);
    }

    public function testRefusesAChangedPackageAndAnotherKey(): void
    {
        [$private, $public] = self::key();
        [$other] = self::key();
        foreach ([self::files('changed', Signature::sign('the package', $private)), self::files('the package', Signature::sign('the package', $other))] as $files) {
            try {
                (new Fetch($public, static fn (string $url): string => $files[basename($url)]))->package('1.3.0', $this->target);
                self::fail('accepted');
            } catch (PackageException $e) {
                self::assertStringContainsString('signature', $e->getMessage());
            }
            self::assertFileDoesNotExist($this->target);
        }
    }

    public function testTheSumOfASignedFileOnly(): void
    {
        [$private, $public] = self::key();
        file_put_contents($this->target, 'the package');
        $signature = $this->target . '.sig';
        file_put_contents($signature, Signature::sign('the package', $private));
        try {
            self::assertSame(hash('sha256', 'the package'), Signature::sumOf($this->target, $signature, $public));
            file_put_contents($this->target, 'changed');
            $this->expectException(PackageException::class);
            Signature::sumOf($this->target, $signature, $public);
        } finally {
            unlink($signature);
        }
    }

    /** @return array<string, string> */
    private static function files(string $package, string $signature): array
    {
        return ['threadcare-1.3.0.zip' => $package, 'threadcare-1.3.0.zip.sig' => $signature];
    }

    /** @return array{string, string} */
    private static function key(): array
    {
        $config = (string) tempnam(sys_get_temp_dir(), 'tc');
        file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config];
        $key = openssl_pkey_new($options);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $private, null, $options);
        unlink($config);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [$private, $details['key']];
    }
}
