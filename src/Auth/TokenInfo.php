<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Auth;

/**
 * Authenticated API token metadata and RBAC scope checks.
 */
final class TokenInfo
{
    /**
     * @param string[] $allowedMethods
     * @param string[] $allowedTables
     */
    public function __construct(
        public readonly int|string $id,
        public readonly string $name,
        public readonly array $allowedMethods = ['*'],
        public readonly array $allowedTables = ['*'],
        public readonly ?int $rateLimit = null,
    ) {
    }

    public function allowsMethod(string $method): bool
    {
        if (in_array('*', $this->allowedMethods, true)) {
            return true;
        }
        return in_array(strtoupper($method), $this->allowedMethods, true);
    }

    public function allowsTable(string $table): bool
    {
        if (in_array('*', $this->allowedTables, true)) {
            return true;
        }
        return in_array($table, $this->allowedTables, true);
    }
}
