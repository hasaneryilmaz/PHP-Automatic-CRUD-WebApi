<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Query;

/**
 * Represents a validated SQL JOIN specification parsed from ?join=...
 */
final class JoinSpec
{
    public function __construct(
        public readonly string $type,
        public readonly string $table,
        public readonly string $localColumn,
        public readonly string $targetColumn,
    ) {
    }
}
