<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Schema;

/**
 * Immutable metadata describing a foreign key relation.
 */
final class ForeignKeySchema
{
    public function __construct(
        public readonly string $column,
        public readonly string $referencedTable,
        public readonly string $referencedColumn,
        public readonly string $constraintName = '',
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function toArray(): array
    {
        return [
            'column' => $this->column,
            'referenced_table' => $this->referencedTable,
            'referenced_column' => $this->referencedColumn,
            'constraint_name' => $this->constraintName,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            column: (string) $data['column'],
            referencedTable: (string) $data['referenced_table'],
            referencedColumn: (string) $data['referenced_column'],
            constraintName: (string) ($data['constraint_name'] ?? ''),
        );
    }
}
