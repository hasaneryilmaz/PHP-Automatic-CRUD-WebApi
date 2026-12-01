<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Docs;

use Hascoding\WebApi\Config;
use Hascoding\WebApi\Schema\ColumnSchema;
use Hascoding\WebApi\Schema\SchemaInspector;
use Hascoding\WebApi\Schema\TableSchema;

/**
 * Generates an OpenAPI 3.0.3 specification and Swagger UI page from live database schemas.
 */
final class OpenApiGenerator
{
    public function __construct(
        private readonly SchemaInspector $schemaInspector,
        private readonly Config $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function generateSpec(string $serverUrl = '/api'): array
    {
        $tables = $this->schemaInspector->getAllTables(false);
        $schemas = [
            'ErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'error' => ['type' => 'string'],
                    'details' => ['type' => 'object'],
                ],
            ],
            'BulkDeleteRequest' => [
                'type' => 'object',
                'properties' => [
                    'ids' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'column' => ['type' => 'string'],
                    'values' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ];

        $paths = [
            '/health' => [
                'get' => [
                    'tags' => ['System'],
                    'summary' => 'API & database health check',
                    'security' => [],
                    'responses' => [
                        '200' => ['description' => 'Service is healthy'],
                    ],
                ],
            ],
        ];

        foreach ($tables as $tableName => $tableSchema) {
            $schemas[$tableName] = $this->buildReadSchema($tableSchema);
            $schemas[$tableName . 'Input'] = $this->buildWriteSchema($tableSchema);
            $paths = array_merge($paths, $this->buildTablePaths($tableSchema));
        }

        $joinFormat = $this->config->getString('JOIN_RESPONSE_FORMAT', 'nested');

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'PHP Automatic CRUD Web API',
                'version' => '2.0.0',
                'description' => "Automatically generated REST API from your database schema.\n\n"
                    . "- **Auth:** Send raw token in `Authorization: Bearer <token>` or `X-API-Key: <token>`.\n"
                    . "- **Column Selection:** `?fields=col1,col2` (aliases: `select`, `columns`, `table.*`) and `?exclude=col1,col2`.\n"
                    . "- **Filtering:** `?col=val` or `?filter[col][op]=val` (`eq`, `ne`, `gt`, `gte`, `lt`, `lte`, `like`, `in`, `null`).\n"
                    . "- **Joins & Relations:** `?join=table:local_col=target_col` (`left`|`inner`) or `?include=relation`. Default join output format: `{$joinFormat}`.",
            ],
            'servers' => [
                ['url' => $serverUrl],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Send raw API token (not token_hash). Example: demo-secret-token-change-me',
                    ],
                    'ApiKeyHeader' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Key',
                        'description' => 'Send raw API token (not token_hash). Example: demo-secret-token-change-me',
                    ],
                ],
                'schemas' => $schemas,
            ],
            'security' => [
                ['BearerAuth' => []],
                ['ApiKeyHeader' => []],
            ],
            'paths' => $paths,
        ];
    }

    public function swaggerHtml(string $specUrl = 'openapi.json'): string
    {
        $escapedUrl = htmlspecialchars($specUrl, ENT_QUOTES, 'UTF-8');
        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>PHP Automatic CRUD Web API - Swagger UI</title>
  <link rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">
  <style>
    body { margin: 0; background: #fafafa; }
  </style>
</head>
<body>
  <div id="swagger-ui"></div>
  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js"></script>
  <script>
    window.onload = function () {
      window.ui = SwaggerUIBundle({
        url: "{$escapedUrl}",
        dom_id: '#swagger-ui',
        presets: [SwaggerUIBundle.presets.apis],
        layout: "BaseLayout",
        persistAuthorization: true
      });
    };
  </script>
</body>
</html>
HTML;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReadSchema(TableSchema $table): array
    {
        $visible = $this->schemaInspector->getVisibleColumnNames($table);
        $properties = [];

        foreach ($visible as $colName) {
            $col = $table->getColumn($colName);
            if ($col !== null) {
                $properties[$colName] = $this->mapColumnToOpenApi($col);
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWriteSchema(TableSchema $table): array
    {
        $properties = [];
        $required = [];

        foreach ($table->columns as $col) {
            if ($col->isAutoIncrement) {
                continue;
            }
            $properties[$col->name] = $this->mapColumnToOpenApi($col);
            if (!$col->nullable && $col->defaultValue === null) {
                $required[] = $col->name;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];
        if ($required !== []) {
            $schema['required'] = $required;
        }
        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapColumnToOpenApi(ColumnSchema $col): array
    {
        $spec = match ($col->dataType) {
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number', 'format' => 'float'],
            'bool' => ['type' => 'boolean'],
            'date' => ['type' => 'string', 'format' => 'date'],
            'datetime' => ['type' => 'string', 'format' => 'date-time'],
            'json' => ['type' => 'object'],
            default => ['type' => 'string'],
        };

        if ($col->maxLength !== null) {
            $spec['maxLength'] = $col->maxLength;
        }
        if ($col->nullable) {
            $spec['nullable'] = true;
        }

        return $spec;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildQueryParameters(TableSchema $table, bool $includePagination): array
    {
        $params = [];

        if ($includePagination) {
            $defaultLimit = $this->config->getInt('API_DEFAULT_LIMIT', 10);
            $maxLimit = $this->config->getInt('API_MAX_LIMIT', 100);
            $params[] = ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]];
            $params[] = ['name' => 'limit', 'in' => 'query', 'description' => "Records per page (max {$maxLimit})", 'schema' => ['type' => 'integer', 'default' => $defaultLimit]];
        }

        $params[] = ['name' => 'sort', 'in' => 'query', 'description' => 'Comma-separated columns (prefix with - for DESC, supports table.col)', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'order', 'in' => 'query', 'description' => 'Default sort direction when sort prefix is omitted', 'schema' => ['type' => 'string', 'enum' => ['ASC', 'DESC']]];
        $params[] = ['name' => 'fields', 'in' => 'query', 'description' => 'Comma-separated columns to return (aliases: select, columns; supports * and table.*)', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'exclude', 'in' => 'query', 'description' => 'Comma-separated columns to exclude from response (supports table.col)', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'search', 'in' => 'query', 'description' => 'Case-insensitive LIKE search across text/string columns', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true, 'description' => 'Structured filter: filter[col]=val or filter[col][op]=val (eq, ne, gt, gte, lt, lte, like, in, null)', 'schema' => ['type' => 'object']];
        $params[] = ['name' => 'include', 'in' => 'query', 'description' => 'Comma-separated relations to batch-load (FK or naming convention)', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'join', 'in' => 'query', 'description' => 'Dynamic SQL join: table:local_col=target_col or inner:table:local_col=target_col', 'schema' => ['type' => 'string']];
        $params[] = ['name' => 'join_format', 'in' => 'query', 'description' => 'Override JOIN_RESPONSE_FORMAT (nested or flat)', 'schema' => ['type' => 'string', 'enum' => ['nested', 'flat']]];

        if ($table->hasSoftDelete()) {
            $params[] = ['name' => 'with_trashed', 'in' => 'query', 'description' => 'Include soft-deleted records', 'schema' => ['type' => 'boolean']];
            $params[] = ['name' => 'only_trashed', 'in' => 'query', 'description' => 'Return only soft-deleted records', 'schema' => ['type' => 'boolean']];
        }

        return $params;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTablePaths(TableSchema $table): array
    {
        $name = $table->name;
        $pk = $table->primaryKey ?? 'id';

        $errorResponses = [
            '400' => ['description' => 'Bad request / invalid query parameter', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '401' => ['description' => 'Missing, invalid, or expired token', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '403' => ['description' => 'Forbidden by token RBAC scope', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
            '429' => ['description' => 'Rate limit exceeded', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
        ];

        $paths = [
            "/{$name}" => [
                'get' => [
                    'tags' => [$name],
                    'summary' => "List records from {$name}",
                    'parameters' => $this->buildQueryParameters($table, true),
                    'responses' => [
                        '200' => [
                            'description' => 'Paginated list of records',
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'success' => ['type' => 'boolean', 'example' => true],
                                            'this_page' => ['type' => 'integer'],
                                            'per_page' => ['type' => 'integer'],
                                            'total_page' => ['type' => 'integer'],
                                            'total_records' => ['type' => 'integer'],
                                            'data' => ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}"]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ] + $errorResponses,
                ],
                'post' => [
                    'tags' => [$name],
                    'summary' => "Create one or more records in {$name}",
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => [
                                    'oneOf' => [
                                        ['$ref' => "#/components/schemas/{$name}Input"],
                                        ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$name}Input"]],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'responses' => [
                        '201' => ['description' => 'Record(s) created'],
                        '422' => ['description' => 'Validation failed', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorResponse']]]],
                    ] + $errorResponses,
                ],
            ],
            "/{$name}/{{$pk}}" => [
                'get' => [
                    'tags' => [$name],
                    'summary' => "Get record from {$name} by {$pk}",
                    'parameters' => array_merge(
                        [['name' => $pk, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                        $this->buildQueryParameters($table, false)
                    ),
                    'responses' => [
                        '200' => ['description' => 'Record found'],
                        '404' => ['description' => 'Record not found'],
                    ] + $errorResponses,
                ],
                'put' => [
                    'tags' => [$name],
                    'summary' => "Replace record in {$name} by {$pk}",
                    'parameters' => [
                        ['name' => $pk, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => "#/components/schemas/{$name}Input"],
                            ],
                        ],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Record updated'],
                        '404' => ['description' => 'Record not found'],
                        '422' => ['description' => 'Validation failed'],
                    ] + $errorResponses,
                ],
                'patch' => [
                    'tags' => [$name],
                    'summary' => "Partially update record in {$name} by {$pk}",
                    'parameters' => [
                        ['name' => $pk, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => "#/components/schemas/{$name}Input"],
                            ],
                        ],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Record updated'],
                        '404' => ['description' => 'Record not found'],
                        '422' => ['description' => 'Validation failed'],
                    ] + $errorResponses,
                ],
                'delete' => [
                    'tags' => [$name],
                    'summary' => "Delete record in {$name} by {$pk}",
                    'parameters' => [
                        ['name' => $pk, 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ['name' => 'force', 'in' => 'query', 'description' => 'Force hard delete on soft-deletable tables', 'schema' => ['type' => 'boolean']],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Record deleted'],
                        '404' => ['description' => 'Record not found'],
                    ] + $errorResponses,
                ],
            ],
            "/{$name}/{column}/{value}" => [
                'get' => [
                    'tags' => [$name],
                    'summary' => "Filter records in {$name} by column value",
                    'parameters' => array_merge(
                        [
                            ['name' => 'column', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                            ['name' => 'value', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                        ],
                        $this->buildQueryParameters($table, true)
                    ),
                    'responses' => [
                        '200' => ['description' => 'Matching records'],
                        '404' => ['description' => 'No matching records'],
                    ] + $errorResponses,
                ],
            ],
            "/{$name}/bulk" => [
                'delete' => [
                    'tags' => [$name],
                    'summary' => "Bulk delete records from {$name}",
                    'parameters' => [
                        ['name' => 'force', 'in' => 'query', 'description' => 'Force hard delete on soft-deletable tables', 'schema' => ['type' => 'boolean']],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/BulkDeleteRequest'],
                            ],
                        ],
                    ],
                    'responses' => [
                        '200' => ['description' => 'Records deleted'],
                    ] + $errorResponses,
                ],
            ],
        ];

        if ($this->config->getBool('API_ALLOW_DELETE_ALL', false)) {
            $paths["/{$name}/delete"] = [
                'delete' => [
                    'tags' => [$name],
                    'summary' => "Delete all records in {$name}",
                    'parameters' => [
                        ['name' => 'force', 'in' => 'query', 'description' => 'Force hard delete on soft-deletable tables', 'schema' => ['type' => 'boolean']],
                    ],
                    'responses' => [
                        '200' => ['description' => 'All records deleted'],
                    ] + $errorResponses,
                ],
            ];
        }

        return $paths;
    }
}
