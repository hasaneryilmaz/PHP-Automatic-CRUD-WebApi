<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Http;

/**
 * Represents an outgoing HTTP response with JSON/HTML/No-Content helpers.
 */
final class Response
{
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private int $statusCode,
        private mixed $body,
        array $headers = [],
        private readonly bool $isJson = true,
    ) {
        $this->headers = $headers;
        if ($this->isJson && !isset($this->headers['Content-Type'])) {
            $this->headers['Content-Type'] = 'application/json; charset=utf-8';
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $statusCode = 200, array $headers = []): self
    {
        return new self($statusCode, $data, $headers, true);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function error(string $message, int $statusCode = 400, array $details = []): self
    {
        $payload = [
            'success' => false,
            'error' => $message,
        ];
        if ($details !== []) {
            $payload['details'] = $details;
        }
        return self::json($payload, $statusCode);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $statusCode = 200, array $headers = []): self
    {
        $headers['Content-Type'] = 'text/html; charset=utf-8';
        return new self($statusCode, $html, $headers, false);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function noContent(array $headers = []): self
    {
        return new self(204, null, $headers, false);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function body(): mixed
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function send(): void
    {
        http_response_code($this->statusCode);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }

        if ($this->body === null || $this->statusCode === 204) {
            return;
        }

        if ($this->isJson) {
            echo json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        echo (string) $this->body;
    }
}
