<?php

declare(strict_types=1);

use Hascoding\WebApi\Application;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Http\Response;

$rootDir = dirname(__DIR__);
$composerAutoload = $rootDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

if (is_file($composerAutoload)) {
    require_once $composerAutoload;
} else {
    // Lightweight PSR-4 fallback if deployed without running `composer install`
    spl_autoload_register(static function (string $class) use ($rootDir): void {
        $prefix = 'Hascoding\\WebApi\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
        $file = $rootDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

try {
    /** @var callable(string): array{0: \Hascoding\WebApi\Config, 1: \Hascoding\WebApi\Database} $bootstrap */
    $bootstrap = require __DIR__ . DIRECTORY_SEPARATOR . 'DbConnect.php';
    [$config, $db] = $bootstrap($rootDir);

    $app = new Application($db, $config);
    $request = Request::fromGlobals($config->getString('API_BASE_PATH', '/api'));
    $response = $app->handle($request);
    $response->send();
} catch (\Throwable $e) {
    Response::error('Service unavailable: ' . $e->getMessage(), 500)->send();
}
