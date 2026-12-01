<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Auth;

use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Http\Response;
use Hascoding\WebApi\Schema\SchemaInspector;

/**
 * Authenticates requests via Bearer token, X-API-Key header, or optional query parameter,
 * enforcing token expiration, active status, and RBAC scopes (methods + tables).
 */
final class Authenticator
{
    public function __construct(
        private readonly Database $db,
        private readonly SchemaInspector $schema,
        private readonly Config $config,
    ) {
    }

    /**
     * Returns TokenInfo on success, or an error Response (401/403) on failure.
     */
    public function authenticate(Request $request, ?string $targetTable = null): TokenInfo|Response
    {
        if (!$this->config->getBool('AUTH_ENABLED', true)) {
            return new TokenInfo(0, 'anonymous', ['*'], ['*']);
        }

        $rawToken = $this->extractToken($request);
        if ($rawToken === null || $rawToken === '') {
            return Response::error('Missing API access token. Provide Authorization: Bearer <token> or X-API-Key header.', 401);
        }

        $authTable = $this->config->getString('AUTH_TABLE', 'hascoding_api_auth');
        $tableSchema = $this->schema->getTableSchema($authTable, true);
        if ($tableSchema === null) {
            return Response::error("Authentication table '{$authTable}' was not found.", 500);
        }

        $row = $this->findTokenRow($authTable, $rawToken, $tableSchema->hasColumn('token_hash'), $tableSchema->hasColumn('auth_token'));
        if ($row === null) {
            return Response::error('Invalid access token.', 401);
        }

        if (array_key_exists('is_active', $row) && !(bool) $row['is_active']) {
            return Response::error('This access token is disabled.', 403);
        }

        if (!empty($row['last_date'])) {
            $expiresAt = strtotime((string) $row['last_date']);
            if ($expiresAt !== false && $expiresAt < time()) {
                return Response::error('Access token has expired.', 401);
            }
        }

        $tokenInfo = new TokenInfo(
            id: $row['id'] ?? 0,
            name: (string) ($row['name'] ?? 'token_' . ($row['id'] ?? '0')),
            allowedMethods: self::parseScopeList($row['permissions'] ?? $row['allowed_methods'] ?? '*', true),
            allowedTables: self::parseScopeList($row['allowed_tables'] ?? '*', false),
            rateLimit: isset($row['rate_limit']) && $row['rate_limit'] !== null ? (int) $row['rate_limit'] : null,
        );

        if (!$tokenInfo->allowsMethod($request->method)) {
            return Response::error("Token does not have permission for HTTP {$request->method} requests.", 403);
        }

        if ($targetTable !== null && !$tokenInfo->allowsTable($targetTable)) {
            return Response::error("Token does not have access to table '{$targetTable}'.", 403);
        }

        return $tokenInfo;
    }

    private function extractToken(Request $request): ?string
    {
        $authHeader = $request->header('authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $matches)) {
            return trim($matches[1]);
        }

        $apiKeyHeader = $request->header('x-api-key');
        if ($apiKeyHeader !== null && trim($apiKeyHeader) !== '') {
            return trim($apiKeyHeader);
        }

        if ($this->config->getBool('AUTH_ALLOW_QUERY_TOKEN', true)) {
            $queryToken = $request->queryParam('auth_token') ?? $request->queryParam('auth_key');
            if (is_string($queryToken) && trim($queryToken) !== '') {
                return trim($queryToken);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findTokenRow(string $authTable, string $rawToken, bool $hasHashCol, bool $hasPlainCol): ?array
    {
        $pdo = $this->db->pdo();
        $quotedTable = $this->db->quoteIdentifier($authTable);
        $tokenHash = hash('sha256', $rawToken);

        if ($hasHashCol) {
            $hashCol = $this->db->quoteIdentifier('token_hash');
            $stmt = $pdo->prepare("SELECT * FROM {$quotedTable} WHERE {$hashCol} = :hash LIMIT 1");
            $stmt->execute([':hash' => $tokenHash]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                return $row;
            }
        }

        if ($hasPlainCol && $this->config->getBool('AUTH_ALLOW_PLAINTEXT_TOKENS', true)) {
            $plainCol = $this->db->quoteIdentifier('auth_token');
            $stmt = $pdo->prepare("SELECT * FROM {$quotedTable} WHERE {$plainCol} = :token LIMIT 1");
            $stmt->execute([':token' => $rawToken]);
            $row = $stmt->fetch();
            if (is_array($row) && hash_equals((string) $row['auth_token'], $rawToken)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    private static function parseScopeList(mixed $raw, bool $uppercase): array
    {
        if ($raw === null || $raw === '' || $raw === '*') {
            return ['*'];
        }

        $items = [];
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $items = array_map('strval', $decoded);
                }
            } else {
                $items = explode(',', $trimmed);
            }
        } elseif (is_array($raw)) {
            $items = array_map('strval', $raw);
        }

        $cleaned = [];
        foreach ($items as $item) {
            $val = trim($item);
            if ($val === '') {
                continue;
            }
            $cleaned[] = $uppercase ? strtoupper($val) : $val;
        }

        return $cleaned === [] ? ['*'] : $cleaned;
    }
}
