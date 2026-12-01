<?php

declare(strict_types=1);

/**
 * Router script for PHP's built-in development server:
 *   php -S 127.0.0.1:8000 router.php
 */
$uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$fullPath = __DIR__ . $uriPath;

if ($uriPath !== '/' && is_file($fullPath)) {
    return false;
}

if (str_starts_with($uriPath, '/api')) {
    $trimmed = ltrim(substr($uriPath, 4), '/');
    $_GET['tur'] = $trimmed;
    require __DIR__ . '/api/index.php';
    return true;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => true,
    'message' => 'PHP Automatic CRUD Web API is running.',
    'endpoints' => [
        'health' => '/api/health',
        'docs' => '/api/docs',
        'openapi' => '/api/openapi.json',
    ],
]);
return true;
