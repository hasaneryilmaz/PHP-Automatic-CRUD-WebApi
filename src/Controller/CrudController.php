<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Controller;

use Hascoding\WebApi\Auth\ForbiddenException;
use Hascoding\WebApi\Auth\TokenInfo;
use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Http\Response;
use Hascoding\WebApi\Query\QueryBuilder;
use Hascoding\WebApi\Query\RelationLoader;
use Hascoding\WebApi\Schema\SchemaInspector;
use Hascoding\WebApi\Schema\TableSchema;
use Hascoding\WebApi\Validation\Validator;
use InvalidArgumentException;
use PDO;

/**
 * Handles automatic RESTful CRUD operations for any exposed database table.
 */
final class CrudController
{
    public function __construct(
        private readonly Database $db,
        private readonly SchemaInspector $schemaInspector,
        private readonly QueryBuilder $queryBuilder,
        private readonly RelationLoader $relationLoader,
        private readonly Validator $validator,
        private readonly Config $config,
    ) {
    }

    /**
     * @param string[] $segments Path segments after table name
     */
    public function handle(Request $request, string $table, array $segments, ?TokenInfo $token = null): Response
    {
        $schema = $this->schemaInspector->getTableSchema($table);
        if ($schema === null) {
            return Response::error("Table '{$table}' was not found or is not accessible.", 404);
        }

        try {
            return match ($request->method) {
                'GET' => $this->handleGet($request, $schema, $segments, $token),
                'POST' => $this->handlePost($request, $schema),
                'PUT' => $this->handleUpdate($request, $schema, $segments, true),
                'PATCH' => $this->handleUpdate($request, $schema, $segments, false),
                'DELETE' => $this->handleDelete($request, $schema, $segments),
                default => Response::error("HTTP method '{$request->method}' is not allowed.", 405),
            };
        } catch (ForbiddenException $e) {
            return Response::error($e->getMessage(), 403);
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage(), 400);
        }
    }

    /**
     * @param string[] $segments
     */
    private function handleGet(Request $request, TableSchema $schema, array $segments, ?TokenInfo $token): Response
    {
        $baseEquals = $this->resolveTargetFilter($schema, $segments, allowEmpty: true);

        $include = $request->queryParam('include') ?? $request->queryParam('with');
        $hasInclude = is_string($include) && trim($include) !== '';
        $requiredBaseColumns = [];
        $ignoredFieldPrefixes = [];

        if ($hasInclude) {
            $analysis = $this->relationLoader->analyzeIncludes($schema, $include, $token);
            $requiredBaseColumns = $analysis['required_base_columns'];
            foreach ($analysis['plans'] as $plan) {
                $ignoredFieldPrefixes[] = $plan['name'];
                $ignoredFieldPrefixes[] = $plan['target_table'];
            }
            $ignoredFieldPrefixes = array_values(array_unique($ignoredFieldPrefixes));
        }

        $result = $this->queryBuilder->selectPaginated(
            $schema,
            $request,
            $baseEquals,
            $token,
            $requiredBaseColumns,
            $ignoredFieldPrefixes
        );

        // Preserve 404 when querying a specific record by column/id and nothing matches
        if ($baseEquals !== [] && $result['total_records'] === 0) {
            return Response::error('Record not found.', 404);
        }

        if ($hasInclude) {
            $result['data'] = $this->relationLoader->load($schema, $result['data'], $include, $token, $request);
            foreach ($result['temporary_columns'] as $tempCol) {
                foreach ($result['data'] as &$row) {
                    unset($row[$tempCol]);
                }
            }
        }

        return Response::json([
            'success' => true,
            'this_page' => $result['this_page'],
            'per_page' => $result['per_page'],
            'total_page' => $result['total_page'],
            'total_records' => $result['total_records'],
            'data' => $result['data'],
        ], 200);
    }

    private function handlePost(Request $request, TableSchema $schema): Response
    {
        $payload = $request->jsonBody();
        if ($payload === null || $payload === []) {
            return Response::error('Request body must be a non-empty JSON object or array of objects.', 400);
        }

        $isBulk = array_is_list($payload);
        $records = $isBulk ? $payload : [$payload];

        $strictColumns = $this->config->getBool('API_STRICT_COLUMNS', true);
        $sanitizedRecords = [];

        foreach ($records as $index => $item) {
            if (!is_array($item) || $item === []) {
                return Response::error("Record at index {$index} must be a non-empty JSON object.", 400);
            }
            $validation = $this->validator->validate($schema, $item, true, $strictColumns);
            if (!$validation['valid']) {
                return Response::error('Validation failed.', 422, [
                    'index' => $index,
                    'errors' => $validation['errors'],
                ]);
            }
            $sanitizedRecords[] = $validation['sanitized'];
        }

        $pdo = $this->db->pdo();
        $insertedIds = [];
        $pdo->beginTransaction();

        try {
            foreach ($sanitizedRecords as $row) {
                $insertedIds[] = $this->insertRow($schema, $row);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($isBulk) {
            return Response::json([
                'success' => true,
                'message' => count($insertedIds) . ' records created successfully.',
                'inserted_count' => count($insertedIds),
                'inserted_ids' => $insertedIds,
            ], 201);
        }

        $createdId = $insertedIds[0];
        $createdRecord = $createdId !== null && $schema->primaryKey !== null
            ? $this->fetchSingleVisibleRecord($schema, $schema->primaryKey, $createdId)
            : null;

        return Response::json([
            'success' => true,
            'message' => 'Record created successfully.',
            'id' => $createdId,
            'data' => $createdRecord,
        ], 201);
    }

    /**
     * @param string[] $segments
     */
    private function handleUpdate(Request $request, TableSchema $schema, array $segments, bool $requireAllFields): Response
    {
        $target = $this->resolveTargetFilter($schema, $segments, allowEmpty: false);
        $payload = $request->jsonBody();
        if ($payload === null || $payload === [] || array_is_list($payload)) {
            return Response::error('Request body must be a non-empty JSON object.', 400);
        }

        $strictColumns = $this->config->getBool('API_STRICT_COLUMNS', true);
        $validation = $this->validator->validate($schema, $payload, $requireAllFields, $strictColumns);
        if (!$validation['valid']) {
            return Response::error('Validation failed.', 422, ['errors' => $validation['errors']]);
        }

        $sanitized = $validation['sanitized'];
        if ($sanitized === []) {
            return Response::error('No valid updatable columns were provided.', 400);
        }

        [$targetCol, $targetVal] = [array_key_first($target), $target[array_key_first($target)]];

        // Check existence first so identical-value updates return 200 instead of false 404
        if (!$this->recordExists($schema, $targetCol, $targetVal)) {
            return Response::error('Record not found.', 404);
        }

        $setClauses = [];
        $params = [];
        $i = 0;
        foreach ($sanitized as $col => $val) {
            $ph = ':u' . $i++;
            $setClauses[] = $this->db->quoteIdentifier($col) . " = {$ph}";
            $params[$ph] = $val;
        }

        $params[':target_val'] = $targetVal;
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $quotedTargetCol = $this->db->quoteIdentifier($targetCol);

        $softDeleteGuard = $schema->hasSoftDelete()
            ? ' AND ' . $this->db->quoteIdentifier('deleted_at') . ' IS NULL'
            : '';

        $sql = "UPDATE {$quotedTable} SET " . implode(', ', $setClauses) . " WHERE {$quotedTargetCol} = :target_val{$softDeleteGuard}";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        $updated = $this->fetchSingleVisibleRecord($schema, $targetCol, $targetVal);

        return Response::json([
            'success' => true,
            'message' => 'Record updated successfully.',
            'affected_rows' => $stmt->rowCount(),
            'data' => $updated,
        ], 200);
    }

    /**
     * @param string[] $segments
     */
    private function handleDelete(Request $request, TableSchema $schema, array $segments): Response
    {
        if (isset($segments[0]) && $segments[0] === 'delete') {
            if (!$this->config->getBool('API_ALLOW_DELETE_ALL', false)) {
                return Response::error('Bulk delete-all is disabled by configuration (API_ALLOW_DELETE_ALL=false).', 403);
            }
            return $this->deleteAll($request, $schema);
        }

        if (isset($segments[0]) && $segments[0] === 'bulk') {
            return $this->handleBulkDelete($request, $schema);
        }

        $target = $this->resolveTargetFilter($schema, $segments, allowEmpty: false);
        $targetCol = array_key_first($target);
        $targetVal = $target[$targetCol];

        $forceHardDelete = in_array(strtolower((string) $request->queryParam('force', 'false')), ['1', 'true', 'yes'], true);
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $quotedCol = $this->db->quoteIdentifier($targetCol);

        if ($schema->hasSoftDelete() && !$forceHardDelete) {
            $deletedCol = $this->db->quoteIdentifier('deleted_at');
            $nowExpr = $this->db->currentTimestampExpression();
            $stmt = $this->db->pdo()->prepare(
                "UPDATE {$quotedTable} SET {$deletedCol} = {$nowExpr} WHERE {$quotedCol} = :val AND {$deletedCol} IS NULL"
            );
            $stmt->execute([':val' => $targetVal]);
            if ($stmt->rowCount() === 0) {
                return Response::error('Record not found or already deleted.', 404);
            }
            return Response::json([
                'success' => true,
                'message' => 'Record soft-deleted successfully.',
                'soft_deleted' => true,
            ], 200);
        }

        $stmt = $this->db->pdo()->prepare("DELETE FROM {$quotedTable} WHERE {$quotedCol} = :val");
        $stmt->execute([':val' => $targetVal]);

        if ($stmt->rowCount() === 0) {
            return Response::error('Record not found.', 404);
        }

        return Response::json([
            'success' => true,
            'message' => 'Record deleted successfully.',
            'soft_deleted' => false,
        ], 200);
    }

    private function handleBulkDelete(Request $request, TableSchema $schema): Response
    {
        $payload = $request->jsonBody();
        if ($payload === null) {
            return Response::error('Request body must be a JSON object with "ids" or "column" and "values".', 400);
        }

        $column = $schema->primaryKey;
        $values = $payload['ids'] ?? null;

        if (isset($payload['column'], $payload['values']) && is_string($payload['column']) && is_array($payload['values'])) {
            $column = $payload['column'];
            $values = $payload['values'];
        }

        if ($column === null || !$schema->hasColumn($column)) {
            return Response::error('A valid column or primary key is required for bulk delete.', 400);
        }
        if (!is_array($values) || $values === []) {
            return Response::error('Provide a non-empty array of values to delete.', 400);
        }

        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $quotedCol = $this->db->quoteIdentifier($column);
        $forceHardDelete = in_array(strtolower((string) $request->queryParam('force', 'false')), ['1', 'true', 'yes'], true);

        if ($schema->hasSoftDelete() && !$forceHardDelete) {
            $deletedCol = $this->db->quoteIdentifier('deleted_at');
            $nowExpr = $this->db->currentTimestampExpression();
            $stmt = $this->db->pdo()->prepare(
                "UPDATE {$quotedTable} SET {$deletedCol} = {$nowExpr} WHERE {$quotedCol} IN ({$placeholders}) AND {$deletedCol} IS NULL"
            );
            $stmt->execute(array_values($values));
            return Response::json([
                'success' => true,
                'message' => $stmt->rowCount() . ' records soft-deleted successfully.',
                'affected_rows' => $stmt->rowCount(),
                'soft_deleted' => true,
            ], 200);
        }

        $stmt = $this->db->pdo()->prepare("DELETE FROM {$quotedTable} WHERE {$quotedCol} IN ({$placeholders})");
        $stmt->execute(array_values($values));

        return Response::json([
            'success' => true,
            'message' => $stmt->rowCount() . ' records deleted successfully.',
            'affected_rows' => $stmt->rowCount(),
            'soft_deleted' => false,
        ], 200);
    }

    private function deleteAll(Request $request, TableSchema $schema): Response
    {
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $forceHardDelete = in_array(strtolower((string) $request->queryParam('force', 'false')), ['1', 'true', 'yes'], true);

        if ($schema->hasSoftDelete() && !$forceHardDelete) {
            $deletedCol = $this->db->quoteIdentifier('deleted_at');
            $nowExpr = $this->db->currentTimestampExpression();
            $stmt = $this->db->pdo()->prepare("UPDATE {$quotedTable} SET {$deletedCol} = {$nowExpr} WHERE {$deletedCol} IS NULL");
            $stmt->execute();
            return Response::json([
                'success' => true,
                'message' => 'All records in the table have been soft-deleted.',
                'affected_rows' => $stmt->rowCount(),
            ], 200);
        }

        $stmt = $this->db->pdo()->prepare("DELETE FROM {$quotedTable}");
        $stmt->execute();

        return Response::json([
            'success' => true,
            'message' => 'All records in the table have been deleted successfully.',
            'affected_rows' => $stmt->rowCount(),
        ], 200);
    }

    /**
     * Resolves /{table}/{id} or /{table}/{column}/{value}.
     *
     * @param string[] $segments
     * @return array<string, mixed>
     */
    private function resolveTargetFilter(TableSchema $schema, array $segments, bool $allowEmpty): array
    {
        if ($segments === []) {
            if ($allowEmpty) {
                return [];
            }
            throw new InvalidArgumentException('Target identifier is required (use /{table}/{id} or /{table}/{column}/{value}).');
        }

        if (count($segments) === 1) {
            if ($schema->primaryKey === null) {
                throw new InvalidArgumentException("Table '{$schema->name}' has no primary key; use /{table}/{column}/{value}.");
            }
            return [$schema->primaryKey => $segments[0]];
        }

        $column = $segments[0];
        $value = $segments[1];
        if (!$schema->hasColumn($column)) {
            throw new InvalidArgumentException("Unknown column '{$column}' in table '{$schema->name}'.");
        }

        return [$column => $value];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertRow(TableSchema $schema, array $row): int|string|null
    {
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $columns = array_keys($row);
        $quotedCols = implode(', ', array_map(fn(string $c): string => $this->db->quoteIdentifier($c), $columns));
        $placeholders = implode(', ', array_map(static fn(int $i): string => ':v' . $i, array_keys($columns)));

        $params = [];
        foreach (array_values($row) as $i => $val) {
            $params[':v' . $i] = $val;
        }

        $sql = "INSERT INTO {$quotedTable} ({$quotedCols}) VALUES ({$placeholders})";

        if ($this->db->driver() === 'pgsql' && $schema->primaryKey !== null) {
            $pk = $this->db->quoteIdentifier($schema->primaryKey);
            $stmt = $this->db->pdo()->prepare("{$sql} RETURNING {$pk}");
            $stmt->execute($params);
            $returned = $stmt->fetchColumn();
            return $returned !== false ? $returned : null;
        }

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        if ($schema->primaryKey !== null && isset($row[$schema->primaryKey])) {
            return $row[$schema->primaryKey];
        }

        $lastId = $this->db->pdo()->lastInsertId();
        return $lastId !== '' && $lastId !== '0' ? $lastId : null;
    }

    private function recordExists(TableSchema $schema, string $column, mixed $value): bool
    {
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $quotedCol = $this->db->quoteIdentifier($column);
        $softDeleteGuard = $schema->hasSoftDelete()
            ? ' AND ' . $this->db->quoteIdentifier('deleted_at') . ' IS NULL'
            : '';

        $stmt = $this->db->pdo()->prepare("SELECT 1 FROM {$quotedTable} WHERE {$quotedCol} = :val{$softDeleteGuard} LIMIT 1");
        $stmt->execute([':val' => $value]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchSingleVisibleRecord(TableSchema $schema, string $column, mixed $value): ?array
    {
        $visible = $this->schemaInspector->getVisibleColumnNames($schema);
        $selectCols = implode(', ', array_map(fn(string $c): string => $this->db->quoteIdentifier($c), $visible));
        $quotedTable = $this->db->quoteIdentifier($schema->name);
        $quotedCol = $this->db->quoteIdentifier($column);

        $stmt = $this->db->pdo()->prepare("SELECT {$selectCols} FROM {$quotedTable} WHERE {$quotedCol} = :val LIMIT 1");
        $stmt->execute([':val' => $value]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }
}
