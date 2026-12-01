<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Schema;

/**
 * Immutable metadata describing a database table, its columns, and foreign keys.
 */
final class TableSchema
{
    /** @var array<string, ColumnSchema> */
    public readonly array $columns;

    /** @var ForeignKeySchema[] */
    public readonly array $foreignKeys;

    /**
     * @param ColumnSchema[] $columns
     * @param ForeignKeySchema[] $foreignKeys
     */
    public function __construct(
        public readonly string $name,
        array $columns,
        public readonly ?string $primaryKey = null,
        array $foreignKeys = [],
    ) {
        $indexed = [];
        foreach ($columns as $column) {
            $indexed[$column->name] = $column;
        }
        $this->columns = $indexed;
        $this->foreignKeys = $foreignKeys;
    }

    public function hasColumn(string $name): bool
    {
        return isset($this->columns[$name]);
    }

    public function getColumn(string $name): ?ColumnSchema
    {
        return $this->columns[$name] ?? null;
    }

    /**
     * @return string[]
     */
    public function columnNames(): array
    {
        return array_keys($this->columns);
    }

    /**
     * @return string[]
     */
    public function searchableColumns(): array
    {
        $names = [];
        foreach ($this->columns as $column) {
            if (in_array($column->dataType, ['string', 'text'], true)) {
                $names[] = $column->name;
            }
        }
        return $names;
    }

    public function hasSoftDelete(): bool
    {
        return isset($this->columns['deleted_at']);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'primary_key' => $this->primaryKey,
            'columns' => array_map(static fn(ColumnSchema $c): array => $c->toArray(), array_values($this->columns)),
            'foreign_keys' => array_map(static fn(ForeignKeySchema $fk): array => $fk->toArray(), $this->foreignKeys),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $columns = array_map(static fn(array $c): ColumnSchema => ColumnSchema::fromArray($c), $data['columns'] ?? []);
        $fks = array_map(static fn(array $fk): ForeignKeySchema => ForeignKeySchema::fromArray($fk), $data['foreign_keys'] ?? []);
        return new self(
            name: (string) $data['name'],
            columns: $columns,
            primaryKey: isset($data['primary_key']) ? (string) $data['primary_key'] : null,
            foreignKeys: $fks,
        );
    }
}
