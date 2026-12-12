<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ThreadCare\Protocol\Inventory;
use ThreadCare\Protocol\Pairing;
use ThreadCare\Protocol\Signature;

/** Against the Joomla test sites: tests/stack/seed-joomla.sh, then tests/stack/pair-joomla.sh. */
final class JoomlaConnectorTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function sites(): iterable
    {
        yield 'Joomla 5' => ['joomla5'];
        yield 'Joomla 6' => ['joomla6'];
        yield 'Joomla 5 on PHP 8.1' => ['joomlafloor'];
    }

    #[DataProvider('sites')]
    public function testTheInventory(string $site): void
    {
        [$url, $secret] = $this->pairing($site);
        [$status, $body] = $this->post($url, $secret);

        self::assertSame(200, $status, $body);
        $inventory = Inventory::fromJson($body);
        self::assertSame('joomla', $inventory->system);
        self::assertSame(134217728, $inventory->memoryLimit === -1 ? 134217728 : $inventory->memoryLimit);
        $core = $inventory->components[0];
        self::assertSame(['core', $inventory->version], [$core->kind, $core->installed]);
        self::assertNotNull($core->offered, 'the test images are not the newest releases');
        self::assertSame([], $inventory->problems);
        $ids = array_map(static fn ($c) => "$c->kind $c->id", $inventory->components);
        self::assertContains('extension plugin:system:threadcare:0', $ids);
        self::assertSame($ids, array_values(array_unique($ids)));
    }

    #[DataProvider('sites')]
    public function testWhoIsNotPairedGetsNotFound(string $site): void
    {
        [$url, $secret] = $this->pairing($site);

        self::assertSame(404, $this->post($url, str_repeat('0', 64))[0], 'wrong secret');
        self::assertSame(404, $this->post($url, null)[0], 'no signature');
        self::assertSame(404, $this->post($url, $secret, '{"call":"update"}')[0], 'a call that does not exist');

        $headers = Signature::headers($secret, 'POST', $this->uri($url), '{"call":"inventory"}');
        self::assertSame(200, $this->send($url, '{"call":"inventory"}', $headers)[0]);
        self::assertSame(404, $this->send($url, '{"call":"inventory"}', $headers)[0], 'replayed');
    }

    #[DataProvider('sites')]
    public function testTheSiteStillAnswersWithTheConnector(string $site): void
    {
        [$url] = $this->pairing($site);

        self::assertNotFalse(file_get_contents(strtok($url, '?') ?: $url));
    }

    /** @return array{string, string} */
    private function pairing(string $site): array
    {
        $file = dirname(__DIR__, 2) . "/.cache/stack/$site.pairing";
        if (!is_file($file)) {
            self::markTestSkipped("$site is not paired (tests/stack/pair-joomla.sh)");
        }
        $pairing = Pairing::decode((string) file_get_contents($file));

        return [$pairing['url'], $pairing['secret']];
    }

    private function uri(string $url): string
    {
        return parse_url($url, PHP_URL_PATH) . '?' . parse_url($url, PHP_URL_QUERY);
    }

    /** @return array{int, string} */
    private function post(string $url, ?string $secret, string $body = '{"call":"inventory"}'): array
    {
        return $this->send($url, $body, $secret === null ? [] : Signature::headers($secret, 'POST', $this->uri($url), $body));
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string}
     */
    private function send(string $url, string $body, array $headers): array
    {
        $lines = "Content-Type: application/json\r\n";
        foreach ($headers as $name => $value) {
            $lines .= "$name: $value\r\n";
        }
        $answer = file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => $lines, 'content' => $body, 'ignore_errors' => true, 'timeout' => 60,
        ]]));
        preg_match('#^HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $match);

        return [(int) ($match[1] ?? 0), (string) $answer];
    }
}
