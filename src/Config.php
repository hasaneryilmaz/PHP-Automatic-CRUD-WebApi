<?php

declare(strict_types=1);

namespace Hascoding\WebApi;

/**
 * Loads environment variables and centralizes API configuration.
 */
final class Config
{
    /** @var array<string, mixed> */
    private array $items;

    /**
     * @param array<string, mixed> $overrides
     */
    public function __construct(array $overrides = [], ?string $envPath = null)
    {
        $env = $envPath !== null && is_file($envPath) ? self::parseEnvFile($envPath) : [];

        $defaults = [
            'DB_DRIVER' => 'mysql',
            'DB_HOST' => '127.0.0.1',
            'DB_PORT' => '3306',
            'DB_NAME' => 'autocreate',
            'DB_USER' => 'root',
            'DB_PASS' => '',
            'DB_CHARSET' => 'utf8mb4',
            'DB_SQLITE_PATH' => '',

            'API_DEBUG' => false,
            'API_DEFAULT_LIMIT' => 10,
            'API_MAX_LIMIT' => 100,
            'API_ALLOW_DELETE_ALL' => false,
            'API_STRICT_COLUMNS' => true,
            'API_BASE_PATH' => '/api',
            'JOIN_RESPONSE_FORMAT' => 'nested',
            'JOIN_MAX_TABLES' => 5,

            'AUTH_ENABLED' => true,
            'AUTH_TABLE' => 'hascoding_api_auth',
            'AUTH_ALLOW_QUERY_TOKEN' => true,
            'AUTH_ALLOW_PLAINTEXT_TOKENS' => true,

            'HIDDEN_TABLES' => 'hascoding_api_auth,hascoding_api_logs',
            'HIDDEN_COLUMNS' => 'password,password_hash,secret,api_secret',
            'TABLE_HIDDEN_COLUMNS' => [],

            'CORS_ENABLED' => true,
            'CORS_ALLOWED_ORIGINS' => '*',
            'CORS_ALLOWED_METHODS' => 'GET,POST,PUT,PATCH,DELETE,OPTIONS',
            'CORS_ALLOWED_HEADERS' => 'Content-Type,Authorization,X-API-Key,X-Requested-With',

            'RATE_LIMIT_ENABLED' => false,
            'RATE_LIMIT_MAX_REQUESTS' => 60,
            'RATE_LIMIT_WINDOW_SECONDS' => 60,

            'SCHEMA_CACHE_TTL' => 0,
            'STORAGE_PATH' => dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage',

            'LOG_ENABLED' => false,
            'LOG_CHANNEL' => 'file',
            'LOG_TABLE' => 'hascoding_api_logs',
        ];

        $this->items = array_merge($defaults, $env, self::readServerEnv(array_keys($defaults)), $overrides);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->items[$key] ?? $default;
    }

    public function getString(string $key, string $default = ''): string
    {
        $val = $this->items[$key] ?? $default;
        return is_scalar($val) ? (string) $val : $default;
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->items[$key] ?? $default;
        return is_numeric($val) ? (int) $val : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $val = $this->items[$key] ?? $default;
        if (is_bool($val)) {
            return $val;
        }
        $normalized = strtolower(trim((string) $val));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
            return false;
        }
        return $default;
    }

    /**
     * @return string[]
     */
    public function getList(string $key): array
    {
        $val = $this->items[$key] ?? [];
        if (is_array($val)) {
            return array_values(array_filter(array_map('trim', array_map('strval', $val)), static fn(string $v): bool => $v !== ''));
        }
        if (!is_string($val) || trim($val) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $val)), static fn(string $v): bool => $v !== ''));
    }

    /**
     * @return array<string, string>
     */
    public static function parseEnvFile(string $path): array
    {
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $parsed = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($trimmed, 0, $pos));
            $value = trim(substr($trimmed, $pos + 1));

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }
            $parsed[$name] = $value;
        }

        return $parsed;
    }

    /**
     * @param string[] $keys
     * @return array<string, string>
     */
    private static function readServerEnv(array $keys): array
    {
        $found = [];
        foreach ($keys as $key) {
            $val = getenv($key);
            if ($val !== false) {
                $found[$key] = $val;
            } elseif (isset($_ENV[$key])) {
                $found[$key] = (string) $_ENV[$key];
            }
        }
        return $found;
    }
}
