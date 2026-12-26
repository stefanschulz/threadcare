<?php

declare(strict_types=1);

namespace ThreadCare\Tests\Unit\Remote;

use PHPUnit\Framework\TestCase;
use ThreadCare\Remote\ReadFailed;
use ThreadCare\Remote\StreamTransport;
use ThreadCare\Site\SiteState;

final class StreamTransportTest extends TestCase
{
    /**
     * Answers one request: the headers at once, then each part after a pause.
     * Arguments: the pause in milliseconds, a header line of its own (or none), then the parts.
     */
    private const SERVER = <<<'PHP'
        $server = stream_socket_server('tcp://127.0.0.1:0');
        echo stream_socket_get_name($server, false), "\n";
        $client = stream_socket_accept($server, 10);
        fread($client, 8192);
        fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\n" . ($argv[2] === '' ? '' : $argv[2] . "\r\n") . "\r\n");
        foreach (array_slice($argv, 3) as $part) {
            usleep((int) $argv[1] * 1000);
            if (!@fwrite($client, $part)) {
                break;
            }
        }
        fclose($client);
        PHP;

    /** @var list<resource> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server, 9);
            proc_close($server);
        }
        $this->servers = [];
    }

    public function testASlowAnswerThatComesInTimeArrives(): void
    {
        $url = $this->serve(200, ['one ', 'two ', 'three']);

        self::assertSame([200, 'one two three'], (new StreamTransport(3))->post($url, [], 'x'));
    }

    public function testAnAnswerInChunksArrivesWholeAndIsHeldToTheSameTime(): void
    {
        $url = $this->serve(200, ["4\r\none \r\n", "3\r\ntwo\r\n", "0\r\n\r\n"], 'Transfer-Encoding: chunked');
        self::assertSame([200, 'one two'], (new StreamTransport(3))->post($url, [], 'x'));

        $url = $this->serve(200, array_fill(0, 40, "1\r\n \r\n"), 'Transfer-Encoding: chunked');
        $began = microtime(true);
        try {
            (new StreamTransport(1))->post($url, [], 'x');
            self::fail('the answer never ended in time');
        } catch (ReadFailed $e) {
            self::assertSame(SiteState::Unreachable, $e->state);
        }
        self::assertLessThan(2.0, microtime(true) - $began);
    }

    public function testACallEndsWithTheTimeoutHoweverTheAnswerTrickles(): void
    {
        $url = $this->serve(200, array_fill(0, 40, ' '));
        $began = microtime(true);

        try {
            (new StreamTransport(1))->post($url, [], 'x');
            self::fail('the answer never ended in time');
        } catch (ReadFailed $e) {
            self::assertSame(SiteState::Unreachable, $e->state);
            self::assertStringContainsString('within 1 s', $e->getMessage());
        }

        self::assertLessThan(2.0, microtime(true) - $began);
    }

    public function testAPageThatTricklesIsNotWaitedForEither(): void
    {
        $url = $this->serve(200, array_fill(0, 40, ' '));
        $began = microtime(true);

        try {
            (new StreamTransport(1))->get($url);
            self::fail('the page never ended in time');
        } catch (ReadFailed $e) {
            self::assertSame(SiteState::Unreachable, $e->state);
        }

        self::assertLessThan(2.0, microtime(true) - $began);
    }

    /** @param list<string> $parts */
    private function serve(int $pause, array $parts, string $header = ''): string
    {
        $process = proc_open([PHP_BINARY, '-r', self::SERVER, (string) $pause, $header, ...$parts], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $this->servers[] = $process;
        $address = trim((string) fgets($pipes[1]));
        self::assertNotSame('', $address, 'the server did not start');

        return "http://$address/";
    }
}
