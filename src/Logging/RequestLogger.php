<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Logging;

use Hascoding\WebApi\Auth\TokenInfo;
use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;

/**
 * Audit-logs API requests to daily JSON-line files or a database table.
 */
final class RequestLogger
{
    public function __construct(
        private readonly Config $config,
        private readonly ?Database $db = null,
    ) {
    }

    public function log(Request $request, int $statusCode, ?TokenInfo $token = null, float $durationMs = 0.0): void
    {
        if (!$this->config->getBool('LOG_ENABLED', false)) {
            return;
        }

        $channel = strtolower($this->config->getString('LOG_CHANNEL', 'file'));
        if ($channel === 'database' && $this->db !== null) {
            $this->logToDatabase($request, $statusCode, $token, $durationMs);
            return;
        }

        $this->logToFile($request, $statusCode, $token, $durationMs);
    }

    private function logToFile(Request $request, int $statusCode, ?TokenInfo $token, float $durationMs): void
    {
        $storage = rtrim($this->config->getString('STORAGE_PATH', dirname(__DIR__, 2) . '/storage'), '/\\');
        $dir = $storage . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $entry = [
            'timestamp' => gmdate('c'),
            'method' => $request->method,
            'path' => $request->path,
            'status' => $statusCode,
            'ip' => $request->ip,
            'token_id' => $token?->id,
            'token_name' => $token?->name,
            'duration_ms' => round($durationMs, 2),
        ];

        $file = $dir . DIRECTORY_SEPARATOR . 'api-' . gmdate('Y-m-d') . '.log';
        @file_put_contents($file, json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private function logToDatabase(Request $request, int $statusCode, ?TokenInfo $token, float $durationMs): void
    {
        if ($this->db === null) {
            return;
        }

        try {
            $table = $this->db->quoteIdentifier($this->config->getString('LOG_TABLE', 'hascoding_api_logs'));
            $stmt = $this->db->pdo()->prepare(
                "INSERT INTO {$table} (token_id, method, path, status_code, ip_address, duration_ms, created_at)
                 VALUES (:token_id, :method, :path, :status_code, :ip, :duration_ms, :created_at)"
            );
            $stmt->execute([
                ':token_id' => $token?->id,
                ':method' => $request->method,
                ':path' => $request->path,
                ':status_code' => $statusCode,
                ':ip' => $request->ip,
                ':duration_ms' => round($durationMs, 2),
                ':created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Never break API responses due to audit logging failures.
        }
    }
}
