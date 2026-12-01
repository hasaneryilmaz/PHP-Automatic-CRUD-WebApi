<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Query;

use Hascoding\WebApi\Auth\ForbiddenException;
use Hascoding\WebApi\Auth\TokenInfo;
use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Schema\SchemaInspector;
use Hascoding\WebApi\Schema\TableSchema;
use InvalidArgumentException;

/**
 * Safely builds parameterized SELECT queries with pagination, sorting, field projection,
 * column exclusion, filtering, full-text LIKE search, soft-delete scoping, and dynamic SQL JOINs.
 */
final class QueryBuilder
{
    private const RESERVED_QUERY_KEYS = [
        'page', 'limit', 'per_page', 'sort', 'order',
        'fields', 'select', 'columns', 'exclude',
        'search', 'filter', 'include', 'with', 'join', 'join_format',
        'with_trashed', 'only_trashed', 'force',
        'auth_token', 'auth_key', 'tur',
    ];

    private int $paramCounter = 0;

    public function __construct(
        private readonly Database $db,
        private readonly SchemaInspector $schemaInspector,
        private readonly Config $config,
    ) {
    }

    /**
     * Executes a paginated SELECT query for a table with optional extra WHERE conditions and JOINs.
     *
     * @param array<string, mixed> $baseEquals Column => value equality filters from path params
     * @param string[] $requiredBaseColumns Extra base columns needed internally (e.g., for RelationLoader)
     * @param string[] $ignoredFieldPrefixes Table/relation prefixes allowed in ?fields / ?exclude for post-load relations
     * @return array{
     *     this_page: int,
     *     per_page: int,
     *     total_page: int,
     *     total_records: int,
     *     temporary_columns: string[],
     *     data: array<int, array<string, mixed>>
     * }
     */
    public function selectPaginated(
        TableSchema $schema,
        Request $request,
        array $baseEquals = [],
        ?TokenInfo $token = null,
        array $requiredBaseColumns = [],
        array $ignoredFieldPrefixes = [],
    ): array {
        $this->paramCounter = 0;
        $params = [];

        $joins = $this->parseJoins($schema, $request, $token);

        /** @var array<string, TableSchema> $tableSchemas */
        $tableSchemas = [$schema->name => $schema];
        /** @var array<string, string[]> $visibleByTable */
        $visibleByTable = [$schema->name => $this->schemaInspector->getVisibleColumnNames($schema)];

        foreach ($joins as $join) {
            $joinedSchema = $this->schemaInspector->getTableSchema($join->table);
            assert($joinedSchema !== null);
            $tableSchemas[$join->table] = $joinedSchema;
            $visibleByTable[$join->table] = $this->schemaInspector->getVisibleColumnNames($joinedSchema);
        }

        $selectedByTable = $this->resolveSelectedColumns(
            $schema,
            $joins,
            $tableSchemas,
            $visibleByTable,
            $request,
            $ignoredFieldPrefixes
        );

        // Ensure relation keys needed by RelationLoader are fetched even if user omitted them in ?fields=
        $temporaryColumns = [];
        foreach ($requiredBaseColumns as $reqCol) {
            if (
                $schema->hasColumn($reqCol)
                && in_array($reqCol, $visibleByTable[$schema->name], true)
                && !in_array($reqCol, $selectedByTable[$schema->name], true)
            ) {
                $selectedByTable[$schema->name][] = $reqCol;
                $temporaryColumns[] = $reqCol;
            }
        }

        $joinSql = $this->buildJoinSql($schema, $joins, $tableSchemas, $request);
        $whereSql = $this->buildWhereClause($schema, $tableSchemas, $visibleByTable, $request, $baseEquals, $params);
        $orderSql = $this->buildOrderByClause($schema, $tableSchemas, $visibleByTable, $request);

        $defaultLimit = max(1, $this->config->getInt('API_DEFAULT_LIMIT', 10));
        $maxLimit = max($defaultLimit, $this->config->getInt('API_MAX_LIMIT', 100));

        $rawLimit = $request->queryParam('limit') ?? $request->queryParam('per_page') ?? $defaultLimit;
        $perPage = max(1, min($maxLimit, (int) $rawLimit));
        $page = max(1, (int) $request->queryParam('page', 1));

        $quotedBaseTable = $this->db->quoteIdentifier($schema->name);

        $countSql = "SELECT COUNT(*) FROM {$quotedBaseTable}{$joinSql}{$whereSql}";
        $countStmt = $this->db->pdo()->prepare($countSql);
        $countStmt->execute($params);
        $totalRecords = (int) $countStmt->fetchColumn();

        if ($totalRecords === 0) {
            return [
                'this_page' => 1,
                'per_page' => $perPage,
                'total_page' => 0,
                'total_records' => 0,
                'temporary_columns' => [],
                'data' => [],
            ];
        }

        $totalPages = (int) ceil($totalRecords / $perPage);
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        if ($joins === []) {
            $quotedSelect = implode(', ', array_map(
                fn(string $col): string => $this->qualify($schema->name, $col),
                $selectedByTable[$schema->name]
            ));
            $dataSql = "SELECT {$quotedSelect} FROM {$quotedBaseTable}{$whereSql}{$orderSql} LIMIT {$perPage} OFFSET {$offset}";
            $dataStmt = $this->db->pdo()->prepare($dataSql);
            $dataStmt->execute($params);
            $rows = $dataStmt->fetchAll() ?: [];
        } else {
            $selectExpressions = [];
            foreach ($selectedByTable[$schema->name] as $col) {
                $alias = $this->db->quoteIdentifier('__b__' . $col);
                $selectExpressions[] = $this->qualify($schema->name, $col) . " AS {$alias}";
            }
            foreach ($joins as $join) {
                foreach ($selectedByTable[$join->table] ?? [] as $col) {
                    $alias = $this->db->quoteIdentifier('__j__' . $join->table . '__' . $col);
                    $selectExpressions[] = $this->qualify($join->table, $col) . " AS {$alias}";
                }
            }

            $quotedSelect = implode(', ', $selectExpressions);
            $dataSql = "SELECT {$quotedSelect} FROM {$quotedBaseTable}{$joinSql}{$whereSql}{$orderSql} LIMIT {$perPage} OFFSET {$offset}";
            $dataStmt = $this->db->pdo()->prepare($dataSql);
            $dataStmt->execute($params);
            $rawRows = $dataStmt->fetchAll() ?: [];

            $format = $this->resolveJoinFormat($request);
            $rows = $this->formatJoinedRows($rawRows, $schema->name, $joins, $selectedByTable, $format);
        }

        return [
            'this_page' => $page,
            'per_page' => $perPage,
            'total_page' => $totalPages,
            'total_records' => $totalRecords,
            'temporary_columns' => $temporaryColumns,
            'data' => $rows,
        ];
    }

    /**
     * Extracts raw column selection string from ?fields=, ?select=, or ?columns=.
     */
    public static function extractRawFieldsParam(Request $request): ?string
    {
        foreach (['fields', 'select', 'columns'] as $key) {
            $val = $request->queryParam($key);
            if ($val === null || $val === '') {
                continue;
            }
            if (!is_string($val)) {
                throw new InvalidArgumentException("Query parameter '{$key}' must be a comma-separated list.");
            }
            return $val;
        }
        return null;
    }

    /**
     * Parses and validates ?join=table:local_col=target_col or ?join=inner:table:local_col=target_col.
     *
     * @return JoinSpec[]
     */
    private function parseJoins(TableSchema $baseSchema, Request $request, ?TokenInfo $token): array
    {
        $joinParam = $request->queryParam('join');
        if ($joinParam === null || $joinParam === '') {
            return [];
        }
        if (!is_string($joinParam)) {
            throw new InvalidArgumentException("Query parameter 'join' must be a comma-separated list.");
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $joinParam)), static fn(string $v): bool => $v !== ''));
        $maxJoins = max(1, $this->config->getInt('JOIN_MAX_TABLES', 5));
        if (count($parts) > $maxJoins) {
            throw new InvalidArgumentException("Cannot join more than {$maxJoins} tables in a single query.");
        }

        $baseHidden = $this->schemaInspector->getHiddenColumns($baseSchema->name);
        $seenTables = [$baseSchema->name => true];
        $specs = [];

        foreach ($parts as $part) {
            $tokens = explode(':', $part);
            if (count($tokens) === 2) {
                $joinType = 'LEFT';
                [$targetTable, $condition] = $tokens;
            } elseif (count($tokens) === 3) {
                $rawType = strtoupper(trim($tokens[0]));
                if (!in_array($rawType, ['LEFT', 'INNER'], true)) {
                    throw new InvalidArgumentException("Unsupported join type '{$tokens[0]}'. Use 'left' or 'inner'.");
                }
                $joinType = $rawType;
                $targetTable = $tokens[1];
                $condition = $tokens[2];
            } else {
                throw new InvalidArgumentException(
                    "Invalid join syntax '{$part}'. Expected 'table:local_col=target_col' or 'left|inner:table:local_col=target_col'."
                );
            }

            $targetTable = trim($targetTable);
            if ($targetTable === '' || isset($seenTables[$targetTable])) {
                throw new InvalidArgumentException("Duplicate or invalid join table '{$targetTable}'.");
            }

            if ($token !== null && !$token->allowsTable($targetTable)) {
                throw new ForbiddenException("Token does not have access to joined table '{$targetTable}'.");
            }

            $targetSchema = $this->schemaInspector->getTableSchema($targetTable);
            if ($targetSchema === null) {
                throw new InvalidArgumentException("Joined table '{$targetTable}' was not found or is not accessible.");
            }

            $condParts = explode('=', $condition);
            if (count($condParts) !== 2) {
                throw new InvalidArgumentException("Invalid join condition '{$condition}'. Expected 'local_col=target_col'.");
            }

            $localCol = $this->stripTablePrefix(trim($condParts[0]), $baseSchema->name);
            $targetCol = $this->stripTablePrefix(trim($condParts[1]), $targetTable);

            if (!$baseSchema->hasColumn($localCol) || in_array($localCol, $baseHidden, true)) {
                throw new InvalidArgumentException("Invalid or inaccessible join column '{$localCol}' on table '{$baseSchema->name}'.");
            }

            $targetHidden = $this->schemaInspector->getHiddenColumns($targetTable);
            if (!$targetSchema->hasColumn($targetCol) || in_array($targetCol, $targetHidden, true)) {
                throw new InvalidArgumentException("Invalid or inaccessible join column '{$targetCol}' on table '{$targetTable}'.");
            }

            $seenTables[$targetTable] = true;
            $specs[] = new JoinSpec($joinType, $targetTable, $localCol, $targetCol);
        }

        return $specs;
    }

    private function stripTablePrefix(string $colSpec, string $expectedTable): string
    {
        if (!str_contains($colSpec, '.')) {
            return $colSpec;
        }
        $parts = explode('.', $colSpec, 2);
        if ($parts[0] !== $expectedTable) {
            throw new InvalidArgumentException("Join column prefix '{$parts[0]}' does not match expected table '{$expectedTable}'.");
        }
        return $parts[1];
    }

    /**
     * @param JoinSpec[] $joins
     * @param array<string, TableSchema> $tableSchemas
     * @param array<string, string[]> $visibleByTable
     * @param string[] $ignoredFieldPrefixes
     * @return array<string, string[]>
     */
    private function resolveSelectedColumns(
        TableSchema $baseSchema,
        array $joins,
        array $tableSchemas,
        array $visibleByTable,
        Request $request,
        array $ignoredFieldPrefixes = [],
    ): array {
        $selected = [$baseSchema->name => []];
        foreach ($joins as $join) {
            $selected[$join->table] = [];
        }

        $fieldsParam = self::extractRawFieldsParam($request);
        if ($fieldsParam === null) {
            $selected = $visibleByTable;
        } else {
            $requested = array_values(array_filter(array_map('trim', explode(',', $fieldsParam)), static fn(string $v): bool => $v !== ''));
            if ($requested === []) {
                $selected = $visibleByTable;
            } else {
                foreach ($requested as $item) {
                    if ($item === '*') {
                        foreach ($visibleByTable[$baseSchema->name] as $col) {
                            if (!in_array($col, $selected[$baseSchema->name], true)) {
                                $selected[$baseSchema->name][] = $col;
                            }
                        }
                        continue;
                    }

                    if (str_contains($item, '.')) {
                        [$prefix, $colPart] = explode('.', $item, 2);
                        $prefix = trim($prefix);
                        $colPart = trim($colPart);

                        if (!isset($tableSchemas[$prefix]) && in_array($prefix, $ignoredFieldPrefixes, true)) {
                            continue;
                        }

                        if ($colPart === '*') {
                            if (!isset($tableSchemas[$prefix])) {
                                throw new InvalidArgumentException("Table '{$prefix}' in 'fields' is not part of this query.");
                            }
                            foreach ($visibleByTable[$prefix] as $col) {
                                if (!in_array($col, $selected[$prefix], true)) {
                                    $selected[$prefix][] = $col;
                                }
                            }
                            continue;
                        }
                    }

                    [$tableName, $colName] = $this->parseQualifiedColumn($item, $baseSchema->name, $tableSchemas, $visibleByTable, 'fields');
                    if (!in_array($colName, $selected[$tableName], true)) {
                        $selected[$tableName][] = $colName;
                    }
                }
            }
        }

        // Apply ?exclude=col1,col2 (supports table.col for joined/included tables)
        $excludeParam = $request->queryParam('exclude');
        if ($excludeParam !== null && $excludeParam !== '') {
            if (!is_string($excludeParam)) {
                throw new InvalidArgumentException("Query parameter 'exclude' must be a comma-separated list.");
            }
            $excluded = array_values(array_filter(array_map('trim', explode(',', $excludeParam)), static fn(string $v): bool => $v !== ''));
            foreach ($excluded as $item) {
                if (str_contains($item, '.')) {
                    [$prefix] = explode('.', $item, 2);
                    $prefix = trim($prefix);
                    if (!isset($tableSchemas[$prefix]) && in_array($prefix, $ignoredFieldPrefixes, true)) {
                        continue;
                    }
                }

                [$tableName, $colName] = $this->parseQualifiedColumn($item, $baseSchema->name, $tableSchemas, $visibleByTable, 'exclude');
                $selected[$tableName] = array_values(array_filter(
                    $selected[$tableName],
                    static fn(string $c): bool => $c !== $colName
                ));
            }
        }

        if ($selected[$baseSchema->name] === []) {
            throw new InvalidArgumentException('At least one base table column must be selected.');
        }

        return $selected;
    }

    /**
     * @param JoinSpec[] $joins
     * @param array<string, TableSchema> $tableSchemas
     */
    private function buildJoinSql(
        TableSchema $baseSchema,
        array $joins,
        array $tableSchemas,
        Request $request,
    ): string {
        if ($joins === []) {
            return '';
        }

        $withTrashed = $this->toBoolFlag($request->queryParam('with_trashed'));
        $clauses = [];

        foreach ($joins as $join) {
            $quotedTarget = $this->db->quoteIdentifier($join->table);
            $leftSide = $this->qualify($baseSchema->name, $join->localColumn);
            $rightSide = $this->qualify($join->table, $join->targetColumn);
            $sql = " {$join->type} JOIN {$quotedTarget} ON {$leftSide} = {$rightSide}";

            $targetSchema = $tableSchemas[$join->table];
            if ($targetSchema->hasSoftDelete() && !$withTrashed) {
                $sql .= ' AND ' . $this->qualify($join->table, 'deleted_at') . ' IS NULL';
            }

            $clauses[] = $sql;
        }

        return implode('', $clauses);
    }

    /**
     * @param array<string, TableSchema> $tableSchemas
     * @param array<string, string[]> $visibleByTable
     * @param array<string, mixed> $baseEquals
     * @param array<string, mixed> $params
     */
    private function buildWhereClause(
        TableSchema $baseSchema,
        array $tableSchemas,
        array $visibleByTable,
        Request $request,
        array $baseEquals,
        array &$params,
    ): string {
        $conditions = [];

        // Soft-delete scoping on base table
        if ($baseSchema->hasSoftDelete()) {
            $deletedCol = $this->qualify($baseSchema->name, 'deleted_at');
            $onlyTrashed = $this->toBoolFlag($request->queryParam('only_trashed'));
            $withTrashed = $this->toBoolFlag($request->queryParam('with_trashed'));
            if ($onlyTrashed) {
                $conditions[] = "{$deletedCol} IS NOT NULL";
            } elseif (!$withTrashed) {
                $conditions[] = "{$deletedCol} IS NULL";
            }
        }

        // Base equality conditions from URL path (e.g., /api/users/id/1)
        foreach ($baseEquals as $col => $val) {
            if (!$baseSchema->hasColumn($col)) {
                throw new InvalidArgumentException("Unknown column '{$col}' in table '{$baseSchema->name}'.");
            }
            $placeholder = $this->nextParam();
            $conditions[] = $this->qualify($baseSchema->name, $col) . " = {$placeholder}";
            $params[$placeholder] = $val;
        }

        // Structured ?filter[col]=val or ?filter[table.col][op]=val
        $filterParam = $request->queryParam('filter');
        if (is_array($filterParam)) {
            foreach ($filterParam as $colSpec => $spec) {
                [$tableName, $colName] = $this->parseQualifiedColumn(
                    (string) $colSpec,
                    $baseSchema->name,
                    $tableSchemas,
                    $visibleByTable,
                    'filter'
                );

                if (!is_array($spec)) {
                    $placeholder = $this->nextParam();
                    $conditions[] = $this->qualify($tableName, $colName) . " = {$placeholder}";
                    $params[$placeholder] = $spec;
                    continue;
                }

                foreach ($spec as $op => $val) {
                    $conditions[] = $this->buildOperatorCondition($tableName, $colName, strtolower((string) $op), $val, $params);
                }
            }
        }

        // Direct column equality query params (e.g. ?status=active)
        foreach ($request->query as $key => $val) {
            $keyStr = (string) $key;
            if (in_array($keyStr, self::RESERVED_QUERY_KEYS, true) || is_array($val)) {
                continue;
            }
            if ($baseSchema->hasColumn($keyStr)) {
                if (!in_array($keyStr, $visibleByTable[$baseSchema->name], true)) {
                    throw new InvalidArgumentException("Invalid or inaccessible filter column '{$keyStr}'.");
                }
                $placeholder = $this->nextParam();
                $conditions[] = $this->qualify($baseSchema->name, $keyStr) . " = {$placeholder}";
                $params[$placeholder] = $val;
            }
        }

        // ?search=keyword across visible text/string columns of base and joined tables
        $search = $request->queryParam('search');
        if (is_string($search) && trim($search) !== '') {
            $orClauses = [];
            $placeholder = $this->nextParam();
            $params[$placeholder] = '%' . strtolower(trim($search)) . '%';

            foreach ($tableSchemas as $tName => $tSchema) {
                $searchable = array_values(array_intersect($tSchema->searchableColumns(), $visibleByTable[$tName]));
                foreach ($searchable as $col) {
                    $orClauses[] = 'LOWER(' . $this->qualify($tName, $col) . ") LIKE {$placeholder}";
                }
            }

            if ($orClauses !== []) {
                $conditions[] = '(' . implode(' OR ', $orClauses) . ')';
            }
        }

        return $conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildOperatorCondition(string $table, string $column, string $op, mixed $value, array &$params): string
    {
        $qualifiedCol = $this->qualify($table, $column);

        if ($op === 'null') {
            return $this->toBoolFlag($value) ? "{$qualifiedCol} IS NULL" : "{$qualifiedCol} IS NOT NULL";
        }

        if ($op === 'in') {
            $values = is_array($value) ? $value : explode(',', (string) $value);
            $values = array_values(array_filter(array_map('trim', array_map('strval', $values)), static fn(string $v): bool => $v !== ''));
            if ($values === []) {
                throw new InvalidArgumentException("Filter 'in' for column '{$column}' requires at least one value.");
            }
            $placeholders = [];
            foreach ($values as $v) {
                $ph = $this->nextParam();
                $placeholders[] = $ph;
                $params[$ph] = $v;
            }
            return "{$qualifiedCol} IN (" . implode(', ', $placeholders) . ')';
        }

        if ($op === 'like') {
            $ph = $this->nextParam();
            $strVal = (string) $value;
            $params[$ph] = str_contains($strVal, '%') ? strtolower($strVal) : '%' . strtolower($strVal) . '%';
            return "LOWER({$qualifiedCol}) LIKE {$ph}";
        }

        $sqlOp = match ($op) {
            'eq' => '=',
            'ne', 'neq' => '!=',
            'gt' => '>',
            'gte' => '>=',
            'lt' => '<',
            'lte' => '<=',
            default => throw new InvalidArgumentException("Unsupported filter operator '{$op}'."),
        };

        $ph = $this->nextParam();
        $params[$ph] = $value;
        return "{$qualifiedCol} {$sqlOp} {$ph}";
    }

    /**
     * @param array<string, TableSchema> $tableSchemas
     * @param array<string, string[]> $visibleByTable
     */
    private function buildOrderByClause(
        TableSchema $baseSchema,
        array $tableSchemas,
        array $visibleByTable,
        Request $request,
    ): string {
        $sortParam = $request->queryParam('sort');
        $orderParam = strtoupper((string) $request->queryParam('order', 'ASC'));
        $defaultDir = $orderParam === 'DESC' ? 'DESC' : 'ASC';

        if (!is_string($sortParam) || trim($sortParam) === '') {
            if ($baseSchema->primaryKey !== null && in_array($baseSchema->primaryKey, $visibleByTable[$baseSchema->name], true)) {
                return ' ORDER BY ' . $this->qualify($baseSchema->name, $baseSchema->primaryKey) . ' ASC';
            }
            return '';
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $sortParam)), static fn(string $v): bool => $v !== ''));
        $clauses = [];

        foreach ($parts as $part) {
            $dir = $defaultDir;
            $colSpec = $part;
            if (str_starts_with($part, '-')) {
                $dir = 'DESC';
                $colSpec = substr($part, 1);
            } elseif (str_starts_with($part, '+')) {
                $dir = 'ASC';
                $colSpec = substr($part, 1);
            }

            [$tableName, $colName] = $this->parseQualifiedColumn($colSpec, $baseSchema->name, $tableSchemas, $visibleByTable, 'sort');
            $clauses[] = $this->qualify($tableName, $colName) . " {$dir}";
        }

        return $clauses === [] ? '' : ' ORDER BY ' . implode(', ', $clauses);
    }

    /**
     * @param array<string, TableSchema> $tableSchemas
     * @param array<string, string[]> $visibleByTable
     * @return array{0: string, 1: string}
     */
    private function parseQualifiedColumn(
        string $colSpec,
        string $baseTable,
        array $tableSchemas,
        array $visibleByTable,
        string $context,
    ): array {
        if (str_contains($colSpec, '.')) {
            $parts = explode('.', $colSpec, 2);
            $table = trim($parts[0]);
            $col = trim($parts[1]);
        } else {
            $table = $baseTable;
            $col = trim($colSpec);
        }

        if (!isset($tableSchemas[$table])) {
            throw new InvalidArgumentException("Table '{$table}' in '{$context}' is not part of this query.");
        }

        if (!$tableSchemas[$table]->hasColumn($col) || !in_array($col, $visibleByTable[$table], true)) {
            throw new InvalidArgumentException("Invalid or inaccessible {$context} column '{$colSpec}'.");
        }

        return [$table, $col];
    }

    private function resolveJoinFormat(Request $request): string
    {
        $queryFormat = $request->queryParam('join_format');
        if (is_string($queryFormat) && trim($queryFormat) !== '') {
            $normalized = strtolower(trim($queryFormat));
            if (!in_array($normalized, ['nested', 'flat'], true)) {
                throw new InvalidArgumentException("Invalid join_format '{$queryFormat}'. Expected 'nested' or 'flat'.");
            }
            return $normalized;
        }

        $envFormat = strtolower(trim($this->config->getString('JOIN_RESPONSE_FORMAT', 'nested')));
        return in_array($envFormat, ['nested', 'flat'], true) ? $envFormat : 'nested';
    }

    /**
     * @param array<int, array<string, mixed>> $rawRows
     * @param JoinSpec[] $joins
     * @param array<string, string[]> $selectedByTable
     * @return array<int, array<string, mixed>>
     */
    private function formatJoinedRows(
        array $rawRows,
        string $baseTable,
        array $joins,
        array $selectedByTable,
        string $format,
    ): array {
        $formatted = [];

        foreach ($rawRows as $raw) {
            $row = [];
            foreach ($selectedByTable[$baseTable] as $col) {
                $row[$col] = $raw['__b__' . $col] ?? null;
            }

            foreach ($joins as $join) {
                $cols = $selectedByTable[$join->table] ?? [];
                if ($cols === []) {
                    continue;
                }

                if ($format === 'flat') {
                    foreach ($cols as $col) {
                        $row[$join->table . '__' . $col] = $raw['__j__' . $join->table . '__' . $col] ?? null;
                    }
                    continue;
                }

                $nested = [];
                $allNull = true;
                foreach ($cols as $col) {
                    $val = $raw['__j__' . $join->table . '__' . $col] ?? null;
                    if ($val !== null) {
                        $allNull = false;
                    }
                    $nested[$col] = $val;
                }
                $row[$join->table] = $allNull ? null : $nested;
            }

            $formatted[] = $row;
        }

        return $formatted;
    }

    private function qualify(string $table, string $column): string
    {
        return $this->db->quoteIdentifier($table) . '.' . $this->db->quoteIdentifier($column);
    }

    private function nextParam(): string
    {
        return ':p' . $this->paramCounter++;
    }

    private function toBoolFlag(mixed $val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        return in_array(strtolower((string) $val), ['1', 'true', 'yes'], true);
    }
}
