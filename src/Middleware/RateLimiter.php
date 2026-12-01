<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Middleware;

use Hascoding\WebApi\Config;

/**
 * Simple file-backed fixed-window rate limiter keyed by token ID or client IP.
 */
final class RateLimiter
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{allowed: bool, limit: int, remaining: int, reset: int}
     */
    public function check(string $key, ?int $limitOverride = null): array
    {
        $limit = $limitOverride ?? $this->config->getInt('RATE_LIMIT_MAX_REQUESTS', 60);
        $window = max(1, $this->config->getInt('RATE_LIMIT_WINDOW_SECONDS', 60));

        if (!$this->config->getBool('RATE_LIMIT_ENABLED', false) || $limit <= 0) {
            return [
                'allowed' => true,
                'limit' => $limit,
                'remaining' => $limit,
                'reset' => time() + $window,
            ];
        }

        $storage = rtrim($this->config->getString('STORAGE_PATH', dirname(__DIR__, 2) . '/storage'), '/\\');
        $dir = $storage . DIRECTORY_SEPARATOR . 'ratelimit';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $file = $dir . DIRECTORY_SEPARATOR . sha1($key) . '.json';
        $now = time();
        $data = ['count' => 0, 'reset' => $now + $window];

        if (is_file($file)) {
            $raw = @file_get_contents($file);
            $decoded = $raw !== false ? json_decode($raw, true) : null;
            if (is_array($decoded) && isset($decoded['reset'], $decoded['count']) && (int) $decoded['reset'] > $now) {
                $data = [
                    'count' => (int) $decoded['count'],
                    'reset' => (int) $decoded['reset'],
                ];
            }
        }

        if ($data['count'] >= $limit) {
            return [
                'allowed' => false,
                'limit' => $limit,
                'remaining' => 0,
                'reset' => $data['reset'],
            ];
        }

        $data['count']++;
        @file_put_contents($file, json_encode($data), LOCK_EX);

        return [
            'allowed' => true,
            'limit' => $limit,
            'remaining' => max(0, $limit - $data['count']),
            'reset' => $data['reset'],
        ];
    }
}
