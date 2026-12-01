<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Http;

/**
 * Represents an incoming HTTP request in a testable, SAPI-independent way.
 */
final class Request
{
    /** @var array<string, string> */
    public readonly array $headers;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        array $headers = [],
        public readonly string $rawBody = '',
        public readonly string $ip = '127.0.0.1',
    ) {
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower((string) $k)] = (string) $v;
        }
        $this->headers = $normalized;
    }

    public static function fromGlobals(string $basePath = '/api'): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Support Apache .htaccess ?tur= rewrite as well as standard REQUEST_URI
        if (isset($_GET['tur']) && is_string($_GET['tur'])) {
            $path = trim($_GET['tur'], '/');
        } else {
            $uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
            $trimmedBase = '/' . trim($basePath, '/');
            if ($trimmedBase !== '/' && str_starts_with($uriPath, $trimmedBase)) {
                $uriPath = substr($uriPath, strlen($trimmedBase));
            }
            $path = trim($uriPath, '/');
        }

        $query = $_GET;
        unset($query['tur']);

        $headers = [];
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                $headers[(string) $name] = is_array($value) ? implode(', ', $value) : (string) $value;
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', substr($key, 5));
                $headers[$name] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        $rawBody = file_get_contents('php://input');
        $ip = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        if (str_contains($ip, ',')) {
            $ip = trim(explode(',', $ip)[0]);
        }

        return new self(
            method: $method,
            path: $path,
            query: $query,
            headers: $headers,
            rawBody: $rawBody === false ? '' : $rawBody,
            ip: $ip,
        );
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function queryParam(string $name, mixed $default = null): mixed
    {
        return $this->query[$name] ?? $default;
    }

    /**
     * Decodes JSON body. Returns null if body is empty; throws on malformed JSON.
     *
     * @return array<mixed>|null
     */
    public function jsonBody(): ?array
    {
        if (trim($this->rawBody) === '') {
            return null;
        }
        $decoded = json_decode($this->rawBody, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid JSON payload: ' . json_last_error_msg());
        }
        return $decoded;
    }
}
