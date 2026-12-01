<?php

declare(strict_types=1);

use Hascoding\WebApi\Config;
use Hascoding\WebApi\Database;

/**
 * Legacy configuration bridge.
 * Prefer configuring connection settings in the project root `.env` file.
 * Values below are used only when `.env` does not override them.
 */
return static function (string $rootDir): array {
    $envFile = $rootDir . DIRECTORY_SEPARATOR . '.env';
    $config = new Config([], is_file($envFile) ? $envFile : null);
    $db = Database::fromConfig($config);

    return [$config, $db];
};
