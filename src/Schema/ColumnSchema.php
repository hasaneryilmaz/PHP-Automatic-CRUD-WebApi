<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Schema;

/**
 * Immutable metadata describing a database column.
 */
final class ColumnSchema
{
    public function __construct(
        public readonly string $name,
        public readonly string $rawType,
        public readonly string $dataType,
        public readonly bool $nullable,
        public readonly mixed $defaultValue,
        public readonly bool $isPrimaryKey,
        public readonly bool $isAutoIncrement,
        public readonly ?int $maxLength = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'raw_type' => $this->rawType,
            'data_type' => $this->dataType,
            'nullable' => $this->nullable,
            'default_value' => $this->defaultValue,
            'is_primary_key' => $this->isPrimaryKey,
            'is_auto_increment' => $this->isAutoIncrement,
            'max_length' => $this->maxLength,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) $data['name'],
            rawType: (string) $data['raw_type'],
            dataType: (string) $data['data_type'],
            nullable: (bool) $data['nullable'],
            defaultValue: $data['default_value'] ?? null,
            isPrimaryKey: (bool) $data['is_primary_key'],
            isAutoIncrement: (bool) $data['is_auto_increment'],
            maxLength: isset($data['max_length']) ? (int) $data['max_length'] : null,
        );
    }
}
