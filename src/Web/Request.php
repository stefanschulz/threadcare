<?php

declare(strict_types=1);

namespace ThreadCare\Web;

/** What the pages read of a request. */
final readonly class Request
{
    /**
     * @param array<string, string> $query
     * @param array<string, string> $post
     * @param array<string, string> $cookies
     * @param array<string, string> $headers names in lower case
     * @param array<string, string> $files   field name to the temporary file of an upload that arrived whole
     */
    public function __construct(
        public string $method = 'GET',
        public array $query = [],
        public array $post = [],
        public array $cookies = [],
        public array $headers = [],
        public bool $https = false,
        public string $remoteAddress = '',
        public string $path = '/',
        public int $maxExecutionTime = 30,
        public array $files = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $strings = static fn (array $values): array => array_filter($values, 'is_string');
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && str_starts_with($name, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
            }
        }
        $https = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $strings($_GET),
            $strings($_POST),
            $strings($_COOKIE),
            $headers,
            $https,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'),
            (int) ini_get('max_execution_time'),
            self::uploads(),
        );
    }

    /** @return array<string, string> */
    private static function uploads(): array
    {
        $files = [];
        foreach ($_FILES as $name => $file) {
            $path = $file['tmp_name'] ?? null;
            if (($file['error'] ?? null) === UPLOAD_ERR_OK && is_string($path) && is_uploaded_file($path)) {
                $files[(string) $name] = $path;
            }
        }

        return $files;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function query(string $name): ?string
    {
        return $this->query[$name] ?? null;
    }

    public function post(string $name): ?string
    {
        return $this->post[$name] ?? null;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }
}
