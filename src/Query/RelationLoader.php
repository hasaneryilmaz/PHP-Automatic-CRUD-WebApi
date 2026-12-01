<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Query;

use Hascoding\WebApi\Auth\ForbiddenException;
use Hascoding\WebApi\Auth\TokenInfo;
use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Schema\ForeignKeySchema;
use Hascoding\WebApi\Schema\SchemaInspector;
use Hascoding\WebApi\Schema\TableSchema;
use InvalidArgumentException;

/**
 * Batch-loads belongsTo and hasMany related records requested via ?include= or ?with=
 * using explicit foreign keys or naming conventions, while respecting RBAC, hidden columns,
 * ?fields / ?exclude projections, soft deletes, and JOIN_RESPONSE_FORMAT.
 */
final class RelationLoader
{
    public function __construct(
        private readonly Database $db,
        private readonly SchemaInspector $schemaInspector,
        private readonly ?Config $config = null,
    ) {
    }

    /**
     * Resolves included relation metadata and base columns required for hydration.
     *
     * @return array{
     *     relation_names: string[],
     *     required_base_columns: string[],
     *     plans: array<int, array{name: string, kind: 'belongsTo'|'hasMany', target_table: string, foreign_key: ForeignKeySchema}>
     * }
     */
    public function analyzeIncludes(TableSchema $schema, string $includeParam, ?TokenInfo $token = null): array
    {
        $relations = array_values(array_unique(array_filter(
            array_map('trim', explode(',', $includeParam)),
            static fn(string $v): bool => $v !== ''
        )));

        $plans = [];
        $requiredBase = [];

        foreach ($relations as $relation) {
            $belongsToFk = $this->findBelongsToForeignKey($schema, $relation)
                ?? $this->inferBelongsToByConvention($schema, $relation);

            if ($belongsToFk !== null) {
                $this->assertTableAllowed($belongsToFk->referencedTable, $token);
                $plans[] = [
                    'name' => $relation,
                    'kind' => 'belongsTo',
                    'target_table' => $belongsToFk->referencedTable,
                    'foreign_key' => $belongsToFk,
                ];
                if (!in_array($belongsToFk->column, $requiredBase, true)) {
                    $requiredBase[] = $belongsToFk->column;
                }
                continue;
            }

            $hasMany = $this->findHasManyRelation($schema, $relation)
                ?? $this->inferHasManyByConvention($schema, $relation);

            if ($hasMany !== null) {
                $this->assertTableAllowed($hasMany['table'], $token);
                $plans[] = [
                    'name' => $relation,
                    'kind' => 'hasMany',
                    'target_table' => $hasMany['table'],
                    'foreign_key' => $hasMany['foreign_key'],
                ];
                if (!in_array($hasMany['foreign_key']->referencedColumn, $requiredBase, true)) {
                    $requiredBase[] = $hasMany['foreign_key']->referencedColumn;
                }
                continue;
            }

            throw new InvalidArgumentException("Unknown or inaccessible relation '{$relation}' on table '{$schema->name}'.");
        }

        return [
            'relation_names' => $relations,
            'required_base_columns' => $requiredBase,
            'plans' => $plans,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function load(
        TableSchema $schema,
        array $rows,
        string $includeParam,
        ?TokenInfo $token = null,
        ?Request $request = null,
    ): array {
        if ($rows === [] || trim($includeParam) === '') {
            return $rows;
        }

        $analysis = $this->analyzeIncludes($schema, $includeParam, $token);
        $format = $this->resolveFormat($request);

        foreach ($analysis['plans'] as $plan) {
            $targetSchema = $this->schemaInspector->getTableSchema($plan['target_table']);
            if ($targetSchema === null) {
                continue;
            }

            $selectedCols = $this->resolveRelationColumns($plan['name'], $targetSchema, $request);

            if ($plan['kind'] === 'belongsTo') {
                $rows = $this->hydrateBelongsTo($rows, $plan['foreign_key'], $plan['name'], $format, $selectedCols);
            } else {
                $rows = $this->hydrateHasMany($rows, $plan['target_table'], $plan['foreign_key'], $plan['name'], $selectedCols);
            }
        }

        return $rows;
    }

    /**
     * Resolves visible columns for an included relation, honoring ?fields=rel.col and ?exclude=rel.col.
     *
     * @return string[]
     */
    private function resolveRelationColumns(string $relationName, TableSchema $targetSchema, ?Request $request): array
    {
        $visibleCols = $this->schemaInspector->getVisibleColumnNames($targetSchema);
        if ($request === null) {
            return $visibleCols;
        }

        $prefixes = array_values(array_unique([$relationName, $targetSchema->name]));
        $selected = [];
        $hasPrefixMatch = false;

        $fieldsParam = QueryBuilder::extractRawFieldsParam($request);
        if ($fieldsParam !== null) {
            $items = array_values(array_filter(array_map('trim', explode(',', $fieldsParam)), static fn(string $v): bool => $v !== ''));
            foreach ($items as $item) {
                if (!str_contains($item, '.')) {
                    continue;
                }
                [$prefix, $col] = explode('.', $item, 2);
                $prefix = trim($prefix);
                $col = trim($col);
                if (!in_array($prefix, $prefixes, true)) {
                    continue;
                }
                $hasPrefixMatch = true;
                if ($col === '*') {
                    foreach ($visibleCols as $vCol) {
                        if (!in_array($vCol, $selected, true)) {
                            $selected[] = $vCol;
                        }
                    }
                    continue;
                }
                if (!$targetSchema->hasColumn($col) || !in_array($col, $visibleCols, true)) {
                    throw new InvalidArgumentException("Invalid or inaccessible fields column '{$item}'.");
                }
                if (!in_array($col, $selected, true)) {
                    $selected[] = $col;
                }
            }
        }

        if (!$hasPrefixMatch) {
            $selected = $visibleCols;
        }

        $excludeParam = $request->queryParam('exclude');
        if (is_string($excludeParam) && trim($excludeParam) !== '') {
            $items = array_values(array_filter(array_map('trim', explode(',', $excludeParam)), static fn(string $v): bool => $v !== ''));
            foreach ($items as $item) {
                if (!str_contains($item, '.')) {
                    continue;
                }
                [$prefix, $col] = explode('.', $item, 2);
                $prefix = trim($prefix);
                $col = trim($col);
                if (!in_array($prefix, $prefixes, true)) {
                    continue;
                }
                if (!$targetSchema->hasColumn($col) || !in_array($col, $visibleCols, true)) {
                    throw new InvalidArgumentException("Invalid or inaccessible exclude column '{$item}'.");
                }
                $selected = array_values(array_filter($selected, static fn(string $c): bool => $c !== $col));
            }
        }

        return $selected;
    }

    private function assertTableAllowed(string $table, ?TokenInfo $token): void
    {
        if ($token !== null && !$token->allowsTable($table)) {
            throw new ForbiddenException("Token does not have access to included table '{$table}'.");
        }
    }

    private function findBelongsToForeignKey(TableSchema $schema, string $relation): ?ForeignKeySchema
    {
        foreach ($schema->foreignKeys as $fk) {
            if ($this->schemaInspector->isHiddenTable($fk->referencedTable)) {
                continue;
            }
            $derivedName = preg_replace('/_id$/', '', $fk->column);
            if ($fk->referencedTable === $relation || $derivedName === $relation) {
                return $fk;
            }
        }
        return null;
    }

    private function inferBelongsToByConvention(TableSchema $schema, string $relation): ?ForeignKeySchema
    {
        $singular = self::singularize($relation);
        $candidateFkCols = array_values(array_unique([
            $relation . '_id',
            $singular . '_id',
        ]));

        $candidateTables = array_values(array_unique([
            $relation,
            $singular . 's',
            $singular,
        ]));

        foreach ($candidateFkCols as $fkCol) {
            if (!$schema->hasColumn($fkCol)) {
                continue;
            }
            foreach ($candidateTables as $targetTable) {
                $targetSchema = $this->schemaInspector->getTableSchema($targetTable);
                if ($targetSchema !== null && $targetSchema->primaryKey !== null) {
                    return new ForeignKeySchema($fkCol, $targetTable, $targetSchema->primaryKey);
                }
            }
        }

        return null;
    }

    /**
     * @return array{table: string, foreign_key: ForeignKeySchema}|null
     */
    private function findHasManyRelation(TableSchema $schema, string $relation): ?array
    {
        foreach ($this->schemaInspector->getReferencingRelations($schema->name) as $rel) {
            if ($rel['table'] === $relation) {
                return $rel;
            }
        }
        return null;
    }

    /**
     * @return array{table: string, foreign_key: ForeignKeySchema}|null
     */
    private function inferHasManyByConvention(TableSchema $schema, string $relation): ?array
    {
        if ($schema->primaryKey === null) {
            return null;
        }

        $childSchema = $this->schemaInspector->getTableSchema($relation);
        if ($childSchema === null) {
            return null;
        }

        $singularParent = self::singularize($schema->name);
        foreach ([$singularParent . '_id', $schema->name . '_id'] as $candidateCol) {
            if ($childSchema->hasColumn($candidateCol)) {
                return [
                    'table' => $relation,
                    'foreign_key' => new ForeignKeySchema($candidateCol, $schema->name, $schema->primaryKey),
                ];
            }
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $selectedCols
     * @return array<int, array<string, mixed>>
     */
    private function hydrateBelongsTo(
        array $rows,
        ForeignKeySchema $fk,
        string $relationKey,
        string $format,
        array $selectedCols,
    ): array {
        $targetSchema = $this->schemaInspector->getTableSchema($fk->referencedTable);
        if ($targetSchema === null || $selectedCols === []) {
            return $rows;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (isset($row[$fk->column]) && $row[$fk->column] !== null) {
                $ids[] = $row[$fk->column];
            }
        }
        $ids = array_values(array_unique($ids));

        $queryCols = $selectedCols;
        $stripRefCol = false;
        if (!in_array($fk->referencedColumn, $queryCols, true)) {
            $queryCols[] = $fk->referencedColumn;
            $stripRefCol = true;
        }

        $map = [];
        if ($ids !== []) {
            $selectSql = implode(', ', array_map(fn(string $c): string => $this->db->quoteIdentifier($c), $queryCols));
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $quotedTable = $this->db->quoteIdentifier($targetSchema->name);
            $quotedRefCol = $this->db->quoteIdentifier($fk->referencedColumn);

            $softDeleteSql = $targetSchema->hasSoftDelete()
                ? ' AND ' . $this->db->quoteIdentifier('deleted_at') . ' IS NULL'
                : '';

            $stmt = $this->db->pdo()->prepare(
                "SELECT {$selectSql} FROM {$quotedTable} WHERE {$quotedRefCol} IN ({$placeholders}){$softDeleteSql}"
            );
            $stmt->execute($ids);

            foreach ($stmt->fetchAll() as $relatedRow) {
                $key = (string) $relatedRow[$fk->referencedColumn];
                if ($stripRefCol) {
                    unset($relatedRow[$fk->referencedColumn]);
                }
                $map[$key] = $relatedRow;
            }
        }

        foreach ($rows as &$row) {
            $fkVal = $row[$fk->column] ?? null;
            $matched = $fkVal !== null ? ($map[(string) $fkVal] ?? null) : null;

            if ($format === 'flat') {
                foreach ($selectedCols as $col) {
                    $row[$relationKey . '__' . $col] = $matched[$col] ?? null;
                }
            } else {
                $row[$relationKey] = $matched;
            }
        }

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $selectedCols
     * @return array<int, array<string, mixed>>
     */
    private function hydrateHasMany(
        array $rows,
        string $childTable,
        ForeignKeySchema $fk,
        string $relationKey,
        array $selectedCols,
    ): array {
        $childSchema = $this->schemaInspector->getTableSchema($childTable);
        if ($childSchema === null || $selectedCols === []) {
            return $rows;
        }

        $parentIds = [];
        foreach ($rows as $row) {
            if (isset($row[$fk->referencedColumn]) && $row[$fk->referencedColumn] !== null) {
                $parentIds[] = $row[$fk->referencedColumn];
            }
        }
        $parentIds = array_values(array_unique($parentIds));

        if ($parentIds === []) {
            foreach ($rows as &$row) {
                $row[$relationKey] = [];
            }
            return $rows;
        }

        $queryCols = $selectedCols;
        $stripFkCol = false;
        if (!in_array($fk->column, $queryCols, true)) {
            $queryCols[] = $fk->column;
            $stripFkCol = true;
        }

        $selectSql = implode(', ', array_map(fn(string $c): string => $this->db->quoteIdentifier($c), $queryCols));
        $placeholders = implode(', ', array_fill(0, count($parentIds), '?'));
        $quotedTable = $this->db->quoteIdentifier($childSchema->name);
        $quotedFkCol = $this->db->quoteIdentifier($fk->column);

        $softDeleteSql = $childSchema->hasSoftDelete()
            ? ' AND ' . $this->db->quoteIdentifier('deleted_at') . ' IS NULL'
            : '';

        $stmt = $this->db->pdo()->prepare(
            "SELECT {$selectSql} FROM {$quotedTable} WHERE {$quotedFkCol} IN ({$placeholders}){$softDeleteSql}"
        );
        $stmt->execute($parentIds);

        $grouped = [];
        foreach ($stmt->fetchAll() as $childRow) {
            $key = (string) $childRow[$fk->column];
            if ($stripFkCol) {
                unset($childRow[$fk->column]);
            }
            $grouped[$key][] = $childRow;
        }

        foreach ($rows as &$row) {
            $pkVal = $row[$fk->referencedColumn] ?? null;
            $row[$relationKey] = $pkVal !== null ? ($grouped[(string) $pkVal] ?? []) : [];
        }

        return $rows;
    }

    private function resolveFormat(?Request $request): string
    {
        if ($request !== null) {
            $queryFormat = $request->queryParam('join_format');
            if (is_string($queryFormat) && trim($queryFormat) !== '') {
                $normalized = strtolower(trim($queryFormat));
                if (!in_array($normalized, ['nested', 'flat'], true)) {
                    throw new InvalidArgumentException("Invalid join_format '{$queryFormat}'. Expected 'nested' or 'flat'.");
                }
                return $normalized;
            }
        }

        $envFormat = strtolower(trim($this->config?->getString('JOIN_RESPONSE_FORMAT', 'nested') ?? 'nested'));
        return in_array($envFormat, ['nested', 'flat'], true) ? $envFormat : 'nested';
    }

    private static function singularize(string $word): string
    {
        if (str_ends_with($word, 'ies') && strlen($word) > 3) {
            return substr($word, 0, -3) . 'y';
        }
        if (str_ends_with($word, 's') && !str_ends_with($word, 'ss') && strlen($word) > 1) {
            return substr($word, 0, -1);
        }
        return $word;
    }
}
