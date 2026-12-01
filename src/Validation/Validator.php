<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Validation;

use Hascoding\WebApi\Schema\ColumnSchema;
use Hascoding\WebApi\Schema\TableSchema;

/**
 * Validates incoming JSON payloads against the inspected table schema.
 */
final class Validator
{
    /**
     * @param array<string, mixed> $payload
     * @return array{valid: bool, errors: array<string, string[]>, sanitized: array<string, mixed>}
     */
    public function validate(
        TableSchema $schema,
        array $payload,
        bool $requireRequiredFields = true,
        bool $strictColumns = true,
    ): array {
        $errors = [];
        $sanitized = [];

        foreach ($payload as $key => $value) {
            $columnName = (string) $key;
            $column = $schema->getColumn($columnName);

            if ($column === null) {
                if ($strictColumns) {
                    $errors[$columnName][] = "Unknown column '{$columnName}' for table '{$schema->name}'.";
                }
                continue;
            }

            if ($value === null) {
                if (!$column->nullable && !$column->isAutoIncrement && $column->defaultValue === null) {
                    $errors[$columnName][] = "Column '{$columnName}' cannot be null.";
                } else {
                    $sanitized[$columnName] = null;
                }
                continue;
            }

            $validation = $this->validateValue($column, $value);
            if ($validation['error'] !== null) {
                $errors[$columnName][] = $validation['error'];
            } else {
                $sanitized[$columnName] = $validation['value'];
            }
        }

        if ($requireRequiredFields) {
            foreach ($schema->columns as $column) {
                if ($column->isAutoIncrement || $column->nullable || $column->defaultValue !== null) {
                    continue;
                }
                if (!array_key_exists($column->name, $payload)) {
                    $errors[$column->name][] = "Field '{$column->name}' is required.";
                }
            }
        }

        return [
            'valid' => $errors === [],
            'errors' => $errors,
            'sanitized' => $sanitized,
        ];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateValue(ColumnSchema $column, mixed $value): array
    {
        return match ($column->dataType) {
            'int' => $this->validateInt($column, $value),
            'float' => $this->validateFloat($column, $value),
            'bool' => $this->validateBool($column, $value),
            'date' => $this->validateDate($column, $value, false),
            'datetime' => $this->validateDate($column, $value, true),
            'json' => $this->validateJson($column, $value),
            default => $this->validateString($column, $value),
        };
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateInt(ColumnSchema $column, mixed $value): array
    {
        if (is_bool($value) || filter_var($value, FILTER_VALIDATE_INT) === false) {
            return ['value' => null, 'error' => "Field '{$column->name}' must be an integer."];
        }
        return ['value' => (int) $value, 'error' => null];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateFloat(ColumnSchema $column, mixed $value): array
    {
        if (is_bool($value) || !is_numeric($value)) {
            return ['value' => null, 'error' => "Field '{$column->name}' must be a number."];
        }
        return ['value' => (float) $value, 'error' => null];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateBool(ColumnSchema $column, mixed $value): array
    {
        if (is_bool($value)) {
            return ['value' => $value ? 1 : 0, 'error' => null];
        }
        if (in_array($value, [0, 1, '0', '1', 'true', 'false'], true)) {
            $bool = in_array($value, [1, '1', 'true'], true);
            return ['value' => $bool ? 1 : 0, 'error' => null];
        }
        return ['value' => null, 'error' => "Field '{$column->name}' must be a boolean."];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateDate(ColumnSchema $column, mixed $value, bool $withTime): array
    {
        if (!is_string($value) || strtotime($value) === false) {
            $expected = $withTime ? 'valid datetime (e.g. Y-m-d H:i:s)' : 'valid date (e.g. Y-m-d)';
            return ['value' => null, 'error' => "Field '{$column->name}' must be a {$expected}."];
        }
        return ['value' => $value, 'error' => null];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateJson(ColumnSchema $column, mixed $value): array
    {
        if (is_array($value)) {
            return ['value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'error' => null];
        }
        if (is_string($value)) {
            json_decode($value);
            if (json_last_error() === JSON_ERROR_NONE) {
                return ['value' => $value, 'error' => null];
            }
        }
        return ['value' => null, 'error' => "Field '{$column->name}' must be valid JSON."];
    }

    /**
     * @return array{value: mixed, error: ?string}
     */
    private function validateString(ColumnSchema $column, mixed $value): array
    {
        if (!is_scalar($value)) {
            return ['value' => null, 'error' => "Field '{$column->name}' must be a string."];
        }
        $str = (string) $value;
        if ($column->maxLength !== null && mb_strlen($str) > $column->maxLength) {
            return ['value' => null, 'error' => "Field '{$column->name}' exceeds maximum length of {$column->maxLength}."];
        }
        return ['value' => $str, 'error' => null];
    }
}
