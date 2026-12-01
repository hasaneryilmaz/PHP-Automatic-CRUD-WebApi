<?php

declare(strict_types=1);

namespace Hascoding\WebApi;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Multi-driver PDO wrapper supporting MySQL, PostgreSQL, and SQLite.
 */
final class Database
{
    private PDO $pdo;
    private string $driver;

    public function __construct(PDO $pdo, ?string $driver = null)
    {
        $this->pdo = $pdo;
        $this->driver = strtolower($driver ?? (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    public static function fromConfig(Config $config): self
    {
        $driver = strtolower($config->getString('DB_DRIVER', 'mysql'));

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $pdo = match ($driver) {
                'mysql' => new PDO(
                    sprintf(
                        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                        $config->getString('DB_HOST', '127.0.0.1'),
                        $config->getString('DB_PORT', '3306'),
                        $config->getString('DB_NAME', 'autocreate'),
                        $config->getString('DB_CHARSET', 'utf8mb4')
                    ),
                    $config->getString('DB_USER', 'root'),
                    $config->getString('DB_PASS', ''),
                    $options
                ),
                'pgsql' => new PDO(
                    sprintf(
                        'pgsql:host=%s;port=%s;dbname=%s',
                        $config->getString('DB_HOST', '127.0.0.1'),
                        $config->getString('DB_PORT', '5432'),
                        $config->getString('DB_NAME', 'autocreate')
                    ),
                    $config->getString('DB_USER', 'postgres'),
                    $config->getString('DB_PASS', ''),
                    $options
                ),
                'sqlite' => self::createSqlitePdo($config, $options),
                default => throw new RuntimeException("Unsupported database driver: {$driver}"),
            };
        } catch (PDOException $e) {
            throw new RuntimeException('Database connection failed: ' . $e->getMessage(), 0, $e);
        }

        return new self($pdo, $driver);
    }

    /**
     * @param array<int, mixed> $options
     */
    private static function createSqlitePdo(Config $config, array $options): PDO
    {
        $path = $config->getString('DB_SQLITE_PATH', '');
        if ($path === '') {
            $path = $config->getString('DB_NAME', ':memory:');
        }
        $pdo = new PDO('sqlite:' . $path, null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        return $pdo;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function driver(): string
    {
        return $this->driver;
    }

    /**
     * Safely quotes an already-validated table or column identifier.
     */
    public function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new RuntimeException("Invalid SQL identifier: {$identifier}");
        }

        return $this->driver === 'mysql'
            ? "`{$identifier}`"
            : "\"{$identifier}\"";
    }

    public function currentTimestampExpression(): string
    {
        return match ($this->driver) {
            'sqlite' => "datetime('now')",
            default => 'NOW()',
        };
    }
}
