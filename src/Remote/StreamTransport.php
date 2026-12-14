<?php

declare(strict_types=1);

namespace ThreadCare\Remote;

use ThreadCare\Site\SiteState;

/** Plain PHP streams: no extension is needed beyond openssl for HTTPS. Redirects are not followed. */
final class StreamTransport implements Transport, Browser, ApiTransport
{
    private const MAX_BYTES = 4 * 1048576;

    public function __construct(private readonly int $timeout = 60)
    {
    }

    public function post(string $url, array $headers, string $body): array
    {
        // the calls of the protocol are JSON; Joomla's extractor wants a form and says so
        $lines = isset($headers['Content-Type']) ? '' : "Content-Type: application/json\r\n";
        foreach ($headers as $name => $value) {
            $lines .= "$name: $value\r\n";
        }
        return $this->send('POST', $url, $lines, $body);
    }

    public function call(string $method, string $url, array $headers, string $body = ''): array
    {
        $lines = '';
        foreach ($headers as $name => $value) {
            $lines .= "$name: $value\r\n";
        }

        return $this->send($method, $url, $lines, $body);
    }

    /** @return array{int, string} */
    private function send(string $method, string $url, string $lines, string $body): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method, 'header' => $lines, 'content' => $body, 'timeout' => $this->timeout,
            'follow_location' => 0, 'ignore_errors' => true, 'user_agent' => 'ThreadCare',
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            throw new ReadFailed(SiteState::Unreachable, 'No answer: ' . (error_get_last()['message'] ?? 'unknown reason'));
        }
        try {
            $answer = stream_get_contents($stream, self::MAX_BYTES + 1);
            $status = stream_get_meta_data($stream)['wrapper_data'][0] ?? '';
        } finally {
            fclose($stream);
        }
        if ($answer === false || strlen($answer) > self::MAX_BYTES) {
            throw new ReadFailed(SiteState::Refused, 'The answer is too large or broke off.');
        }

        return [preg_match('#^HTTP/\S+ (\d+)#', (string) $status, $match) === 1 ? (int) $match[1] : 0, $answer];
    }

    public function get(string $url): array
    {
        $context = stream_context_create(['http' => [
            'timeout' => $this->timeout, 'follow_location' => 0, 'ignore_errors' => true, 'user_agent' => 'ThreadCare',
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            throw new ReadFailed(SiteState::Unreachable, 'No answer: ' . (error_get_last()['message'] ?? 'unknown reason'));
        }
        try {
            // a page longer than this is cut: what goes wrong shows at its beginning
            $page = stream_get_contents($stream, self::MAX_BYTES);
            $headers = (array) (stream_get_meta_data($stream)['wrapper_data'] ?? []);
        } finally {
            fclose($stream);
        }
        $location = '';
        foreach ($headers as $header) {
            if (is_string($header) && stripos($header, 'Location:') === 0) {
                $location = trim(substr($header, 9));
            }
        }
        $first = $headers[0] ?? '';
        $status = preg_match('#^HTTP/\S+ (\d+)#', is_string($first) ? $first : '', $match) === 1 ? (int) $match[1] : 0;

        return [$status, (string) $page, $location];
    }
}
