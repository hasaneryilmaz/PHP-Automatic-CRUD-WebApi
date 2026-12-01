<?php

declare(strict_types=1);

namespace Hascoding\WebApi\Middleware;

use Hascoding\WebApi\Config;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Http\Response;

/**
 * Applies CORS headers and handles OPTIONS preflight requests.
 */
final class CorsMiddleware
{
    public function __construct(private readonly Config $config)
    {
    }

    public function handlePreflight(Request $request): ?Response
    {
        if ($request->method === 'OPTIONS' && $this->config->getBool('CORS_ENABLED', true)) {
            return $this->applyHeaders($request, Response::noContent());
        }
        return null;
    }

    public function applyHeaders(Request $request, Response $response): Response
    {
        if (!$this->config->getBool('CORS_ENABLED', true)) {
            return $response;
        }

        $allowedOrigins = $this->config->getString('CORS_ALLOWED_ORIGINS', '*');
        $originHeader = $request->header('origin');
        $allowOrigin = '*';

        if ($allowedOrigins !== '*') {
            $list = array_map('trim', explode(',', $allowedOrigins));
            if ($originHeader !== null && in_array($originHeader, $list, true)) {
                $allowOrigin = $originHeader;
            } else {
                $allowOrigin = $list[0] ?? '*';
            }
        }

        return $response
            ->withHeader('Access-Control-Allow-Origin', $allowOrigin)
            ->withHeader('Access-Control-Allow-Methods', $this->config->getString('CORS_ALLOWED_METHODS', 'GET,POST,PUT,PATCH,DELETE,OPTIONS'))
            ->withHeader('Access-Control-Allow-Headers', $this->config->getString('CORS_ALLOWED_HEADERS', 'Content-Type,Authorization,X-API-Key,X-Requested-With'))
            ->withHeader('Vary', 'Origin');
    }
}
