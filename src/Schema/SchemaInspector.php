<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Schema;

use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use PDO;

/**
 * Inspects database tables, columns, and foreign keys across MySQL, PostgreSQL, and SQLite.
 */
final class SchemaInspector
{
    /** @var array<string, TableSchema>|null */
    private ?array $schemas = null;

    /** @var string[] */
    private array $hiddenTables;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
        $hidden = $config->getList('HIDDEN_TABLES');
        $hidden[] = $config->getString('AUTH_TABLE', 'hascoding_api_auth');
        $hidden[] = $config->getString('LOG_TABLE', 'hascoding_api_logs');
        $this->hiddenTables = array_values(array_unique(array_filter($hidden)));
    }

    public function isHiddenTable(string $table): bool
    {
        return in_array($table, $this->hiddenTables, true);
    }

    /**
     * @return string[]
     */
    public function getHiddenColumns(string $table): array
    {
        $global = $this->config->getList('HIDDEN_COLUMNS');
        $perTable = $this->config->get('TABLE_HIDDEN_COLUMNS', []);
        $tableSpecific = is_array($perTable) && isset($perTable[$table]) && is_array($perTable[$table])
            ? $perTable[$table]
            : [];

        return array_values(array_unique(array_merge($global, $tableSpecific)));
    }

    /**
     * @return string[]
     */
    public function getVisibleColumnNames(TableSchema $schema): array
    {
        $hidden = $this->getHiddenColumns($schema->name);
        return array_values(array_filter(
            $schema->columnNames(),
            static fn(string $col): bool => !in_array($col, $hidden, true)
        ));
    }

    /**
     * @return array<string, TableSchema>
     */
    public function getAllTables(bool $includeHidden = false): array
    {
        $this->ensureLoaded();
        assert($this->schemas !== null);

        if ($includeHidden) {
            return $this->schemas;
        }

        return array_filter(
            $this->schemas,
            fn(TableSchema $schema): bool => !$this->isHiddenTable($schema->name)
        );
    }

    public function hasExposedTable(string $table): bool
    {
        if ($this->isHiddenTable($table)) {
            return false;
        }
        $this->ensureLoaded();
        return isset($this->schemas[$table]);
    }

    public function getTableSchema(string $table, bool $allowHidden = false): ?TableSchema
    {
        if (!$allowHidden && $this->isHiddenTable($table)) {
            return null;
        }
        $this->ensureLoaded();
        return $this->schemas[$table] ?? null;
    }

    /**
     * Finds child tables that have a foreign key referencing the given parent table (for hasMany includes).
     *
     * @return array<int, array{table: string, foreign_key: ForeignKeySchema}>
     */
    public function getReferencingRelations(string $parentTable): array
    {
        $relations = [];
        foreach ($this->getAllTables(false) as $tableSchema) {
            foreach ($tableSchema->foreignKeys as $fk) {
                if ($fk->referencedTable === $parentTable) {
                    $relations[] = [
                        'table' => $tableSchema->name,
                        'foreign_key' => $fk,
                    ];
                }
            }
        }
        return $relations;
    }

    public function clearCache(): void
    {
        $this->schemas = null;
        $cacheFile = $this->cacheFilePath();
        if (is_file($cacheFile)) {
            @unlink($cacheFile);
        }
    }

    private function ensureLoaded(): void
    {
        if ($this->schemas !== null) {
            return;
        }

        $ttl = $this->config->getInt('SCHEMA_CACHE_TTL', 0);
        if ($ttl > 0 && $this->loadFromCache($ttl)) {
            return;
        }

        $tableNames = $this->fetchTableNames();
        $loaded = [];
        foreach ($tableNames as $tableName) {
            $loaded[$tableName] = $this->inspectTable($tableName);
        }

        $this->schemas = $loaded;

        if ($ttl > 0) {
            $this->saveToCache($loaded);
        }
    }

    /**
     * @return string[]
     */
    private function fetchTableNames(): array
    {
        $pdo = $this->db->pdo();
        return match ($this->db->driver()) {
            'mysql' => $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: [],
            'pgsql' => $pdo->query(
                "SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename"
            )->fetchAll(PDO::FETCH_COLUMN) ?: [],
            'sqlite' => $pdo->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN) ?: [],
            default => [],
        };
    }

    private function inspectTable(string $table): TableSchema
    {
        return match ($this->db->driver()) {
            'mysql' => $this->inspectMysqlTable($table),
            'pgsql' => $this->inspectPgsqlTable($table),
            'sqlite' => $this->inspectSqliteTable($table),
            default => new TableSchema($table, []),
        };
    }

    private function inspectMysqlTable(string $table): TableSchema
    {
        $pdo = $this->db->pdo();
        $quoted = $this->db->quoteIdentifier($table);
        $rows = $pdo->query("SHOW FULL COLUMNS FROM {$quoted}")->fetchAll();

        $columns = [];
        $primaryKey = null;
        foreach ($rows as $row) {
            $rawType = (string) $row['Type'];
            $isPk = strtoupper((string) $row['Key']) === 'PRI';
            if ($isPk && $primaryKey === null) {
                $primaryKey = (string) $row['Field'];
            }
            $columns[] = new ColumnSchema(
                name: (string) $row['Field'],
                rawType: $rawType,
                dataType: self::normalizeType($rawType),
                nullable: strtoupper((string) $row['Null']) === 'YES',
                defaultValue: $row['Default'],
                isPrimaryKey: $isPk,
                isAutoIncrement: str_contains(strtolower((string) $row['Extra']), 'auto_increment'),
                maxLength: self::extractLength($rawType),
            );
        }

        $fkStmt = $pdo->prepare(
            'SELECT COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME, CONSTRAINT_NAME
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = :table
               AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $fkStmt->execute([':table' => $table]);
        $fks = [];
        foreach ($fkStmt->fetchAll() as $fkRow) {
            $fks[] = new ForeignKeySchema(
                column: (string) $fkRow['COLUMN_NAME'],
                referencedTable: (string) $fkRow['REFERENCED_TABLE_NAME'],
                referencedColumn: (string) $fkRow['REFERENCED_COLUMN_NAME'],
                constraintName: (string) $fkRow['CONSTRAINT_NAME'],
            );
        }

        return new TableSchema($table, $columns, $primaryKey, $fks);
    }

    private function inspectPgsqlTable(string $table): TableSchema
    {
        $pdo = $this->db->pdo();
        $pkStmt = $pdo->prepare(
            "SELECT a.attname
             FROM pg_index i
             JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
             WHERE i.indrelid = :table::regclass AND i.indisprimary"
        );
        $pkStmt->execute([':table' => 'public.' . $table]);
        $pkCols = $pkStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $primaryKey = $pkCols[0] ?? null;

        $colStmt = $pdo->prepare(
            "SELECT column_name, data_type, udt_name, is_nullable, column_default, character_maximum_length
             FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = :table
             ORDER BY ordinal_position"
        );
        $colStmt->execute([':table' => $table]);

        $columns = [];
        foreach ($colStmt->fetchAll() as $row) {
            $name = (string) $row['column_name'];
            $default = $row['column_default'];
            $rawType = (string) $row['data_type'];
            $columns[] = new ColumnSchema(
                name: $name,
                rawType: $rawType,
                dataType: self::normalizeType($rawType),
                nullable: strtoupper((string) $row['is_nullable']) === 'YES',
                defaultValue: $default,
                isPrimaryKey: in_array($name, $pkCols, true),
                isAutoIncrement: is_string($default) && str_contains($default, 'nextval('),
                maxLength: $row['character_maximum_length'] !== null ? (int) $row['character_maximum_length'] : null,
            );
        }

        $fkStmt = $pdo->prepare(
            "SELECT kcu.column_name, ccu.table_name AS referenced_table_name, ccu.column_name AS referenced_column_name, tc.constraint_name
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
             JOIN information_schema.constraint_column_usage ccu
               ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
             WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = 'public' AND tc.table_name = :table"
        );
        $fkStmt->execute([':table' => $table]);
        $fks = [];
        foreach ($fkStmt->fetchAll() as $fkRow) {
            $fks[] = new ForeignKeySchema(
                column: (string) $fkRow['column_name'],
                referencedTable: (string) $fkRow['referenced_table_name'],
                referencedColumn: (string) $fkRow['referenced_column_name'],
                constraintName: (string) $fkRow['constraint_name'],
            );
        }

        return new TableSchema($table, $columns, $primaryKey, $fks);
    }

    private function inspectSqliteTable(string $table): TableSchema
    {
        $pdo = $this->db->pdo();
        $quoted = $this->db->quoteIdentifier($table);
        $rows = $pdo->query("PRAGMA table_info({$quoted})")->fetchAll();

        $pkCount = 0;
        foreach ($rows as $r) {
            if ((int) $r['pk'] > 0) {
                $pkCount++;
            }
        }

        $columns = [];
        $primaryKey = null;
        foreach ($rows as $row) {
            $rawType = (string) ($row['type'] ?: 'TEXT');
            $isPk = (int) $row['pk'] > 0;
            if ($isPk && $primaryKey === null) {
                $primaryKey = (string) $row['name'];
            }
            $isAuto = $isPk && $pkCount === 1 && str_contains(strtoupper($rawType), 'INT');
            $columns[] = new ColumnSchema(
                name: (string) $row['name'],
                rawType: $rawType,
                dataType: self::normalizeType($rawType),
                nullable: ((int) $row['notnull']) === 0 && !$isPk,
                defaultValue: $row['dflt_value'],
                isPrimaryKey: $isPk,
                isAutoIncrement: $isAuto,
                maxLength: self::extractLength($rawType),
            );
        }

        $fkRows = $pdo->query("PRAGMA foreign_key_list({$quoted})")->fetchAll();
        $fks = [];
        foreach ($fkRows as $fkRow) {
            $fks[] = new ForeignKeySchema(
                column: (string) $fkRow['from'],
                referencedTable: (string) $fkRow['table'],
                referencedColumn: (string) ($fkRow['to'] ?: 'id'),
                constraintName: 'fk_' . $table . '_' . (string) $fkRow['from'],
            );
        }

        return new TableSchema($table, $columns, $primaryKey, $fks);
    }

    private static function normalizeType(string $rawType): string
    {
        $lower = strtolower($rawType);
        if (str_contains($lower, 'tinyint(1)') || str_contains($lower, 'bool')) {
            return 'bool';
        }
        if (preg_match('/\b(int|integer|bigint|smallint|tinyint|mediumint|serial)\b/', $lower)) {
            return 'int';
        }
        if (preg_match('/\b(decimal|numeric|float|double|real)\b/', $lower)) {
            return 'float';
        }
        if (str_contains($lower, 'datetime') || str_contains($lower, 'timestamp')) {
            return 'datetime';
        }
        if (preg_match('/\bdate\b/', $lower)) {
            return 'date';
        }
        if (str_contains($lower, 'json')) {
            return 'json';
        }
        if (str_contains($lower, 'text') || str_contains($lower, 'clob')) {
            return 'text';
        }
        return 'string';
    }

    private static function extractLength(string $rawType): ?int
    {
        if (preg_match('/(?:varchar|char)\s*\((\d+)\)/i', $rawType, $m)) {
            return (int) $m[1];
        }
        return null;
    }

    private function cacheFilePath(): string
    {
        $storage = rtrim($this->config->getString('STORAGE_PATH', dirname(__DIR__, 2) . '/storage'), '/\\');
        return $storage . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'schema_' . md5($this->db->driver() . $this->config->getString('DB_NAME')) . '.json';
    }

    private function loadFromCache(int $ttl): bool
    {
        $file = $this->cacheFilePath();
        if (!is_file($file)) {
            return false;
        }
        if ((time() - (int) filemtime($file)) > $ttl) {
            return false;
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return false;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return false;
        }
        $schemas = [];
        foreach ($decoded as $name => $item) {
            $schemas[(string) $name] = TableSchema::fromArray($item);
        }
        $this->schemas = $schemas;
        return true;
    }

    /**
     * @param array<string, TableSchema> $schemas
     */
    private function saveToCache(array $schemas): void
    {
        $file = $this->cacheFilePath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $data = array_map(static fn(TableSchema $s): array => $s->toArray(), $schemas);
        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT), LOCK_EX);
    }
}
