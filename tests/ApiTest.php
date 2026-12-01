<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Tests;

use Hascoding\WebApi\Application;
use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;
use Hascoding\WebApi\Http\Request;
use PDO;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private PDO $pdo;
    private Database $db;
    private string $storageDir;

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'webapi_test_' . uniqid('', true);
        mkdir($this->storageDir, 0775, true);

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('PRAGMA foreign_keys = ON;');
        $this->db = new Database($this->pdo, 'sqlite');

        $schemaSql = file_get_contents(dirname(__DIR__) . '/database/schema.sqlite.sql');
        self::assertIsString($schemaSql);
        $this->pdo->exec($schemaSql);

        // Create test tables with FK and soft-delete
        $this->pdo->exec(<<<SQL
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL,
                password TEXT NOT NULL DEFAULT 'secret',
                age INTEGER NULL,
                status TEXT NOT NULL DEFAULT 'active',
                deleted_at TEXT NULL
            );

            CREATE TABLE orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                total REAL NOT NULL,
                note TEXT NULL,
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            );

            CREATE TABLE empty_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL
            );

            CREATE TABLE categories (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL
            );

            CREATE TABLE posts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                category_id INTEGER NULL,
                title TEXT NOT NULL
            );
        SQL);

        // Insert tokens:
        // 1. Admin hashed token: 'admin-token'
        // 2. Read-only users-only token: 'readonly-users'
        // 3. Expired token: 'expired-token'
        // 4. Legacy plaintext token: 'legacy-token'
        // 5. Inactive token: 'inactive-token'
        $stmt = $this->pdo->prepare(
            'INSERT INTO hascoding_api_auth (name, auth_token, token_hash, permissions, allowed_tables, is_active, last_date)
             VALUES (:name, :plain, :hash, :perm, :tables, :active, :last_date)'
        );
        $stmt->execute([
            ':name' => 'Admin',
            ':plain' => null,
            ':hash' => hash('sha256', 'admin-token'),
            ':perm' => '*',
            ':tables' => '*',
            ':active' => 1,
            ':last_date' => '2099-12-31 23:59:59',
        ]);
        $stmt->execute([
            ':name' => 'ReadOnlyUsers',
            ':plain' => null,
            ':hash' => hash('sha256', 'readonly-users'),
            ':perm' => 'GET',
            ':tables' => 'users',
            ':active' => 1,
            ':last_date' => null,
        ]);
        $stmt->execute([
            ':name' => 'Expired',
            ':plain' => null,
            ':hash' => hash('sha256', 'expired-token'),
            ':perm' => '*',
            ':tables' => '*',
            ':active' => 1,
            ':last_date' => '2020-01-01 00:00:00',
        ]);
        $stmt->execute([
            ':name' => 'Legacy',
            ':plain' => 'legacy-token',
            ':hash' => null,
            ':perm' => '*',
            ':tables' => '*',
            ':active' => 1,
            ':last_date' => '2099-12-31 23:59:59',
        ]);
        $stmt->execute([
            ':name' => 'Inactive',
            ':plain' => null,
            ':hash' => hash('sha256', 'inactive-token'),
            ':perm' => '*',
            ':tables' => '*',
            ':active' => 0,
            ':last_date' => null,
        ]);

        // Seed sample users & orders
        $this->pdo->exec(<<<SQL
            INSERT INTO users (name, email, password, age, status) VALUES
                ('Hasan', 'hasan@example.com', 'hash1', 28, 'active'),
                ('Ayse', 'ayse@example.com', 'hash2', 22, 'active'),
                ('Mehmet', 'mehmet@example.com', 'hash3', 35, 'inactive');
            INSERT INTO orders (user_id, total, note) VALUES
                (1, 150.50, 'First order'),
                (1, 49.90, 'Second order'),
                (2, 99.00, 'Ayse order');
            INSERT INTO categories (title) VALUES ('Dance'), ('Music');
            INSERT INTO posts (user_id, category_id, title) VALUES
                (1, 1, 'Salsa Night'),
                (2, NULL, 'Uncategorized Post');
        SQL);
    }

    protected function tearDown(): void
    {
        $this->deleteDir($this->storageDir);
    }

    private function createApp(array $overrides = []): Application
    {
        $config = new Config(array_merge([
            'STORAGE_PATH' => $this->storageDir,
            'API_DEBUG' => true,
            'CORS_ENABLED' => true,
            'RATE_LIMIT_ENABLED' => false,
            'API_ALLOW_DELETE_ALL' => false,
        ], $overrides));

        return new Application($this->db, $config);
    }

    private function deleteDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->deleteDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testHealthAndCorsPreflight(): void
    {
        $app = $this->createApp();

        $health = $app->handle(new Request('GET', 'health'));
        self::assertSame(200, $health->statusCode());
        self::assertSame('sqlite', $health->body()['driver']);
        self::assertSame('*', $health->headers()['Access-Control-Allow-Origin']);

        $preflight = $app->handle(new Request('OPTIONS', 'users'));
        self::assertSame(204, $preflight->statusCode());
        self::assertArrayHasKey('Access-Control-Allow-Methods', $preflight->headers());
    }

    public function testAuthenticationVariantsAndRbac(): void
    {
        $app = $this->createApp();

        // Missing token -> 401
        $res = $app->handle(new Request('GET', 'users'));
        self::assertSame(401, $res->statusCode());

        // Expired token -> 401
        $res = $app->handle(new Request('GET', 'users', [], ['Authorization' => 'Bearer expired-token']));
        self::assertSame(401, $res->statusCode());

        // Inactive token -> 403
        $res = $app->handle(new Request('GET', 'users', [], ['X-API-Key' => 'inactive-token']));
        self::assertSame(403, $res->statusCode());

        // Legacy query ?auth_key= -> 200
        $res = $app->handle(new Request('GET', 'users', ['auth_key' => 'legacy-token']));
        self::assertSame(200, $res->statusCode());

        // Read-only users-only token -> GET users allowed, POST users forbidden, GET orders forbidden
        $res = $app->handle(new Request('GET', 'users', [], ['Authorization' => 'Bearer readonly-users']));
        self::assertSame(200, $res->statusCode());

        $res = $app->handle(new Request('POST', 'users', [], ['Authorization' => 'Bearer readonly-users'], '{"name":"X","email":"x@x.com"}'));
        self::assertSame(403, $res->statusCode());

        $res = $app->handle(new Request('GET', 'orders', [], ['Authorization' => 'Bearer readonly-users']));
        self::assertSame(403, $res->statusCode());
    }

    public function testHiddenTablesAndHiddenColumnsAreProtected(): void
    {
        $app = $this->createApp();
        $headers = ['Authorization' => 'Bearer admin-token'];

        // Auth table must never be accessible via CRUD
        $authTableRes = $app->handle(new Request('GET', 'hascoding_api_auth', [], $headers));
        self::assertSame(404, $authTableRes->statusCode());

        // Hidden 'password' column must be stripped from responses
        $usersRes = $app->handle(new Request('GET', 'users', [], $headers));
        self::assertSame(200, $usersRes->statusCode());
        foreach ($usersRes->body()['data'] as $row) {
            self::assertArrayNotHasKey('password', $row);
        }

        // Requesting hidden column explicitly in fields or filter must return 400
        $fieldsRes = $app->handle(new Request('GET', 'users', ['fields' => 'id,password'], $headers));
        self::assertSame(400, $fieldsRes->statusCode());
    }

    public function testSqlInjectionAttemptsAreNeutralized(): void
    {
        $app = $this->createApp();
        $headers = ['Authorization' => 'Bearer admin-token'];

        // Attempt SQLi in path value -> safely bound, returns 404 (not SQL error or leaked rows)
        $res = $app->handle(new Request('GET', "users/name/Hasan' OR '1'='1", [], $headers));
        self::assertSame(404, $res->statusCode());

        // Attempt SQLi in column name -> rejected with 400
        $res = $app->handle(new Request('GET', 'users/name;DROP TABLE users/Hasan', [], $headers));
        self::assertSame(400, $res->statusCode());

        // Attempt SQLi in sort -> rejected with 400
        $res = $app->handle(new Request('GET', 'users', ['sort' => 'id; DROP TABLE users'], $headers));
        self::assertSame(400, $res->statusCode());

        // Attempt SQLi in JSON body value -> safely stored as literal string
        $res = $app->handle(new Request(
            'POST',
            'users',
            [],
            $headers,
            json_encode(['name' => "Robert'); DROP TABLE users;--", 'email' => 'bobby@example.com'])
        ));
        self::assertSame(201, $res->statusCode());
        self::assertSame("Robert'); DROP TABLE users;--", $res->body()['data']['name']);
    }

    public function testEmptyTablePaginationDoesNotProduceNegativeLimit(): void
    {
        $app = $this->createApp();
        $res = $app->handle(new Request('GET', 'empty_items', ['page' => 2], ['Authorization' => 'Bearer admin-token']));

        self::assertSame(200, $res->statusCode());
        self::assertSame(0, $res->body()['total_records']);
        self::assertSame(0, $res->body()['total_page']);
        self::assertSame([], $res->body()['data']);
    }

    public function testFilteringSortingSearchFieldsAndRelations(): void
    {
        $app = $this->createApp();
        $headers = ['Authorization' => 'Bearer admin-token'];

        // Filter age >= 25, sort desc by age, select only id,name
        $res = $app->handle(new Request('GET', 'users', [
            'filter' => ['age' => ['gte' => 25]],
            'sort' => '-age',
            'fields' => 'id,name',
        ], $headers));
        self::assertSame(200, $res->statusCode());
        self::assertSame(2, $res->body()['total_records']);
        self::assertSame(['id' => 3, 'name' => 'Mehmet'], $res->body()['data'][0]);
        self::assertSame(['id' => 1, 'name' => 'Hasan'], $res->body()['data'][1]);

        // Search keyword across text columns
        $searchRes = $app->handle(new Request('GET', 'users', ['search' => 'ayse'], $headers));
        self::assertSame(200, $searchRes->statusCode());
        self::assertSame(1, $searchRes->body()['total_records']);
        self::assertSame('Ayse', $searchRes->body()['data'][0]['name']);

        // Include hasMany (users -> orders)
        $hasManyRes = $app->handle(new Request('GET', 'users/1', ['include' => 'orders'], $headers));
        self::assertSame(200, $hasManyRes->statusCode());
        self::assertCount(2, $hasManyRes->body()['data'][0]['orders']);

        // Include belongsTo (orders -> users)
        $belongsToRes = $app->handle(new Request('GET', 'orders/1', ['include' => 'users'], $headers));
        self::assertSame(200, $belongsToRes->statusCode());
        self::assertSame('Hasan', $belongsToRes->body()['data'][0]['users']['name']);
        self::assertArrayNotHasKey('password', $belongsToRes->body()['data'][0]['users']);
    }

    public function testCrudValidationBulkAndSoftDelete(): void
    {
        $app = $this->createApp();
        $headers = ['Authorization' => 'Bearer admin-token'];

        // Invalid JSON -> 400
        $badJson = $app->handle(new Request('POST', 'users', [], $headers, '{bad json'));
        self::assertSame(400, $badJson->statusCode());

        // Missing required field & bad int type -> 422
        $invalid = $app->handle(new Request('POST', 'users', [], $headers, '{"name":"Ali","age":"not-an-int"}'));
        self::assertSame(422, $invalid->statusCode());
        self::assertArrayHasKey('email', $invalid->body()['details']['errors']);
        self::assertArrayHasKey('age', $invalid->body()['details']['errors']);

        // Bulk POST -> 201
        $bulkCreate = $app->handle(new Request('POST', 'users', [], $headers, json_encode([
            ['name' => 'Zeynep', 'email' => 'zeynep@example.com', 'age' => 24],
            ['name' => 'Can', 'email' => 'can@example.com', 'age' => 30],
        ])));
        self::assertSame(201, $bulkCreate->statusCode());
        self::assertSame(2, $bulkCreate->body()['inserted_count']);

        // PATCH partial update (even with same value returns 200)
        $patchRes = $app->handle(new Request('PATCH', 'users/1', [], $headers, '{"age":29}'));
        self::assertSame(200, $patchRes->statusCode());
        self::assertSame(29, $patchRes->body()['data']['age']);

        // Soft delete user 3 -> hidden from normal GET, visible with ?with_trashed=1
        $delRes = $app->handle(new Request('DELETE', 'users/3', [], $headers));
        self::assertSame(200, $delRes->statusCode());
        self::assertTrue($delRes->body()['soft_deleted']);

        $notFoundAfterSoftDel = $app->handle(new Request('GET', 'users/3', [], $headers));
        self::assertSame(404, $notFoundAfterSoftDel->statusCode());

        $withTrashed = $app->handle(new Request('GET', 'users/3', ['with_trashed' => '1'], $headers));
        self::assertSame(200, $withTrashed->statusCode());

        // DeleteAll disabled by default -> 403
        $delAllRes = $app->handle(new Request('DELETE', 'users/delete', [], $headers));
        self::assertSame(403, $delAllRes->statusCode());

        // Bulk delete
        $bulkDel = $app->handle(new Request('DELETE', 'users/bulk', [], $headers, '{"ids":[4,5]}'));
        self::assertSame(200, $bulkDel->statusCode());
        self::assertSame(2, $bulkDel->body()['affected_rows']);
    }

    public function testRateLimitingAndOpenApiDocs(): void
    {
        $app = $this->createApp([
            'RATE_LIMIT_ENABLED' => true,
            'RATE_LIMIT_MAX_REQUESTS' => 2,
            'RATE_LIMIT_WINDOW_SECONDS' => 60,
        ]);
        $headers = ['Authorization' => 'Bearer admin-token'];

        self::assertSame(200, $app->handle(new Request('GET', 'users', [], $headers))->statusCode());
        self::assertSame(200, $app->handle(new Request('GET', 'users', [], $headers))->statusCode());
        $limited = $app->handle(new Request('GET', 'users', [], $headers));
        self::assertSame(429, $limited->statusCode());
        self::assertArrayHasKey('Retry-After', $limited->headers());

        // OpenAPI spec excludes hidden tables & columns
        $specRes = $app->handle(new Request('GET', 'openapi.json'));
        self::assertSame(200, $specRes->statusCode());
        $spec = $specRes->body();
        self::assertSame('3.0.3', $spec['openapi']);
        self::assertArrayHasKey('users', $spec['components']['schemas']);
        self::assertArrayNotHasKey('hascoding_api_auth', $spec['components']['schemas']);
        self::assertArrayNotHasKey('password', $spec['components']['schemas']['users']['properties']);

        // Swagger UI HTML
        $docsRes = $app->handle(new Request('GET', 'docs'));
        self::assertSame(200, $docsRes->statusCode());
        self::assertStringContainsString('swagger-ui', (string) $docsRes->body());
    }

    public function testPutRequiresAllFieldsForceDeleteLoggingAndSchemaCache(): void
    {
        $app = $this->createApp([
            'LOG_ENABLED' => true,
            'LOG_CHANNEL' => 'database',
            'SCHEMA_CACHE_TTL' => 60,
        ]);
        $headers = ['Authorization' => 'Bearer admin-token'];

        // PUT missing required 'email' -> 422
        $putMissing = $app->handle(new Request('PUT', 'users/1', [], $headers, '{"name":"Hasan Updated"}'));
        self::assertSame(422, $putMissing->statusCode());

        // PUT with all required fields -> 200
        $putOk = $app->handle(new Request('PUT', 'users/1', [], $headers, '{"name":"Hasan Updated","email":"hasan2@example.com"}'));
        self::assertSame(200, $putOk->statusCode());
        self::assertSame('Hasan Updated', $putOk->body()['data']['name']);

        // Force hard delete
        $forceDel = $app->handle(new Request('DELETE', 'users/3', ['force' => 'true'], $headers));
        self::assertSame(200, $forceDel->statusCode());
        self::assertFalse($forceDel->body()['soft_deleted']);

        // Verify database request logs recorded
        $logCount = (int) $this->pdo->query('SELECT COUNT(*) FROM hascoding_api_logs')->fetchColumn();
        self::assertSame(3, $logCount);

        // Verify schema cache file was created
        $cacheFiles = glob($this->storageDir . '/cache/schema_*.json');
        self::assertIsArray($cacheFiles);
        self::assertCount(1, $cacheFiles);
    }

    public function testDynamicJoinNestedAndFlatFormatsFromConfigAndQuery(): void
    {
        $headers = ['Authorization' => 'Bearer admin-token'];

        // 1. Default nested format from Config (.env JOIN_RESPONSE_FORMAT=nested)
        $nestedApp = $this->createApp(['JOIN_RESPONSE_FORMAT' => 'nested']);
        $leftJoin = $nestedApp->handle(new Request(
            'GET',
            'posts',
            ['join' => 'users:user_id=id,categories:category_id=id', 'sort' => 'id'],
            $headers
        ));
        self::assertSame(200, $leftJoin->statusCode());
        self::assertSame(2, $leftJoin->body()['total_records']);
        self::assertSame('Hasan', $leftJoin->body()['data'][0]['users']['name']);
        self::assertArrayNotHasKey('password', $leftJoin->body()['data'][0]['users']);
        self::assertSame('Dance', $leftJoin->body()['data'][0]['categories']['title']);
        // Unmatched LEFT JOIN returns null for nested object
        self::assertNull($leftJoin->body()['data'][1]['categories']);

        // 2. INNER JOIN excludes unmatched rows
        $innerJoin = $nestedApp->handle(new Request(
            'GET',
            'posts',
            ['join' => 'inner:categories:category_id=id'],
            $headers
        ));
        self::assertSame(200, $innerJoin->statusCode());
        self::assertSame(1, $innerJoin->body()['total_records']);

        // 3. Flat format configured via Config (.env JOIN_RESPONSE_FORMAT=flat)
        $flatApp = $this->createApp(['JOIN_RESPONSE_FORMAT' => 'flat']);
        $flatRes = $flatApp->handle(new Request(
            'GET',
            'posts',
            [
                'join' => 'users:user_id=id',
                'fields' => 'id,title,users.name,users.email',
                'filter' => ['users.status' => 'active'],
                'sort' => '-users.age',
            ],
            $headers
        ));
        self::assertSame(200, $flatRes->statusCode());
        self::assertSame(2, $flatRes->body()['total_records']);
        self::assertSame('Hasan', $flatRes->body()['data'][0]['users__name']);
        self::assertArrayNotHasKey('users', $flatRes->body()['data'][0]);

        // 4. Query param ?join_format=nested overrides .env flat default
        $overrideRes = $flatApp->handle(new Request(
            'GET',
            'posts/1',
            ['join' => 'users:user_id=id', 'join_format' => 'nested'],
            $headers
        ));
        self::assertSame(200, $overrideRes->statusCode());
        self::assertSame('Hasan', $overrideRes->body()['data'][0]['users']['name']);

        // 5. FK-less convention ?include= on posts (no FOREIGN KEY defined on posts)
        $convInclude = $nestedApp->handle(new Request('GET', 'posts/1', ['include' => 'users'], $headers));
        self::assertSame(200, $convInclude->statusCode());
        self::assertSame('Hasan', $convInclude->body()['data'][0]['users']['name']);

        // 6. Security: joining hidden table, hidden column, or RBAC-disallowed table
        $hiddenJoin = $nestedApp->handle(new Request('GET', 'posts', ['join' => 'hascoding_api_auth:user_id=id'], $headers));
        self::assertSame(400, $hiddenJoin->statusCode());

        $hiddenColJoin = $nestedApp->handle(new Request('GET', 'posts', ['join' => 'users:user_id=password'], $headers));
        self::assertSame(400, $hiddenColJoin->statusCode());

        $rbacDeniedJoin = $nestedApp->handle(new Request(
            'GET',
            'users',
            ['join' => 'orders:id=user_id'],
            ['Authorization' => 'Bearer readonly-users']
        ));
        self::assertSame(403, $rbacDeniedJoin->statusCode());
    }

    public function testColumnSelectionAliasesExcludeWildcardsAndIncludes(): void
    {
        $app = $this->createApp();
        $headers = ['Authorization' => 'Bearer admin-token'];

        // 1. ?select= and ?columns= aliases on single-record and list endpoints
        $selectRes = $app->handle(new Request('GET', 'users/1', ['select' => 'id,name'], $headers));
        self::assertSame(200, $selectRes->statusCode());
        self::assertSame([['id' => 1, 'name' => 'Hasan']], $selectRes->body()['data']);

        $columnsRes = $app->handle(new Request('GET', 'users', ['columns' => 'email', 'limit' => 1], $headers));
        self::assertSame(200, $columnsRes->statusCode());
        self::assertSame([['email' => 'hasan@example.com']], $columnsRes->body()['data']);

        // 2. ?exclude= removes specified columns while keeping remaining visible columns
        $excludeRes = $app->handle(new Request('GET', 'users/1', ['exclude' => 'email,age,deleted_at'], $headers));
        self::assertSame(200, $excludeRes->statusCode());
        self::assertSame([['id' => 1, 'name' => 'Hasan', 'status' => 'active']], $excludeRes->body()['data']);

        // 3. ?fields= with ?include= (belongsTo) omits temporary FK column if not requested and projects relation fields
        $includeFields = $app->handle(new Request(
            'GET',
            'posts/1',
            ['include' => 'users', 'fields' => 'id,title,users.name'],
            $headers
        ));
        self::assertSame(200, $includeFields->statusCode());
        self::assertSame([
            [
                'id' => 1,
                'title' => 'Salsa Night',
                'users' => ['name' => 'Hasan'],
            ],
        ], $includeFields->body()['data']);

        // 4. ?fields= with ?include= (hasMany) projects child columns without leaking base PK if omitted
        $hasManyFields = $app->handle(new Request(
            'GET',
            'users/1',
            ['include' => 'orders', 'fields' => 'name,orders.total'],
            $headers
        ));
        self::assertSame(200, $hasManyFields->statusCode());
        self::assertSame([
            [
                'name' => 'Hasan',
                'orders' => [
                    ['total' => 150.5],
                    ['total' => 49.9],
                ],
            ],
        ], $hasManyFields->body()['data']);

        // 5. Wildcard ?fields=id,users.* with ?join= and ?exclude=users.email
        $wildcardJoin = $app->handle(new Request(
            'GET',
            'posts/1',
            ['join' => 'users:user_id=id', 'fields' => 'id,users.*', 'exclude' => 'users.email,users.deleted_at'],
            $headers
        ));
        self::assertSame(200, $wildcardJoin->statusCode());
        self::assertSame('Hasan', $wildcardJoin->body()['data'][0]['users']['name']);
        self::assertArrayNotHasKey('email', $wildcardJoin->body()['data'][0]['users']);

        // 6. ?join= where no joined columns are selected omits empty joined key cleanly
        $joinBaseOnly = $app->handle(new Request(
            'GET',
            'posts/1',
            ['join' => 'users:user_id=id', 'fields' => 'id,title'],
            $headers
        ));
        self::assertSame(200, $joinBaseOnly->statusCode());
        self::assertArrayNotHasKey('users', $joinBaseOnly->body()['data'][0]);

        // 7. Invalid ?exclude= column or excluding all columns -> 400
        $badExclude = $app->handle(new Request('GET', 'users', ['exclude' => 'nonexistent'], $headers));
        self::assertSame(400, $badExclude->statusCode());

        $emptySelect = $app->handle(new Request('GET', 'users', ['fields' => 'id', 'exclude' => 'id'], $headers));
        self::assertSame(400, $emptySelect->statusCode());
    }
}
