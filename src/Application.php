<?php

declare(strict_types=1);

namespace Hascoding\WebApi;

use Hascoding\WebApi\Auth\Authenticator;
use Hascoding\WebApi\Auth\TokenInfo;
use Hascoding\WebApi\Controller\CrudController;
use Hascoding\WebApi\Docs\OpenApiGenerator;
use Hascoding\WebApi\Http\Request;
use Hascoding\WebApi\Http\Response;
use Hascoding\WebApi\Logging\RequestLogger;
use Hascoding\WebApi\Middleware\CorsMiddleware;
use Hascoding\WebApi\Middleware\RateLimiter;
use Hascoding\WebApi\Query\QueryBuilder;
use Hascoding\WebApi\Query\RelationLoader;
use Hascoding\WebApi\Schema\SchemaInspector;
use Hascoding\WebApi\Validation\Validator;

/**
 * Main HTTP application orchestrating routing, CORS, authentication,
 * rate limiting, automatic CRUD, OpenAPI docs, and audit logging.
 */
final class Application
{
    private readonly SchemaInspector $schemaInspector;
    private readonly Authenticator $authenticator;
    private readonly CorsMiddleware $cors;
    private readonly RateLimiter $rateLimiter;
    private readonly RequestLogger $logger;
    private readonly CrudController $crudController;
    private readonly OpenApiGenerator $openApiGenerator;

    public function __construct(
        private readonly Database $db,
        private readonly Config $config,
    ) {
        $this->schemaInspector = new SchemaInspector($db, $config);
        $this->authenticator = new Authenticator($db, $this->schemaInspector, $config);
        $this->cors = new CorsMiddleware($config);
        $this->rateLimiter = new RateLimiter($config);
        $this->logger = new RequestLogger($config, $db);
        $this->crudController = new CrudController(
            $db,
            $this->schemaInspector,
            new QueryBuilder($db, $this->schemaInspector, $config),
            new RelationLoader($db, $this->schemaInspector, $config),
            new Validator(),
            $config,
        );
        $this->openApiGenerator = new OpenApiGenerator($this->schemaInspector, $config);
    }

    public function handle(Request $request): Response
    {
        $start = microtime(true);
        $token = null;

        $preflight = $this->cors->handlePreflight($request);
        if ($preflight !== null) {
            return $preflight;
        }

        try {
            $segments = $this->splitPath($request->path);
            $first = $segments[0] ?? '';

            if ($first === 'health' && $request->method === 'GET') {
                $response = Response::json([
                    'success' => true,
                    'status' => 'ok',
                    'driver' => $this->db->driver(),
                    'timestamp' => gmdate('c'),
                ]);
                return $this->finalize($request, $response, null, $start);
            }

            if ($first === 'openapi.json' && $request->method === 'GET') {
                $basePath = $this->config->getString('API_BASE_PATH', '/api');
                $response = Response::json($this->openApiGenerator->generateSpec($basePath));
                return $this->finalize($request, $response, null, $start);
            }

            if ($first === 'docs' && $request->method === 'GET') {
                $basePath = rtrim($this->config->getString('API_BASE_PATH', '/api'), '/');
                $specUrl = ($basePath !== '' ? $basePath : '') . '/openapi.json';
                $response = Response::html($this->openApiGenerator->swaggerHtml($specUrl));
                return $this->finalize($request, $response, null, $start);
            }

            $targetTable = $first !== '' ? $first : null;
            $authResult = $this->authenticator->authenticate($request, $targetTable);
            if ($authResult instanceof Response) {
                return $this->finalize($request, $authResult, null, $start);
            }
            $token = $authResult;

            $rateKey = 'token:' . $token->id . ':ip:' . $request->ip;
            $rate = $this->rateLimiter->check($rateKey, $token->rateLimit);
            if (!$rate['allowed']) {
                $retryAfter = max(1, $rate['reset'] - time());
                $rateResponse = Response::error('Rate limit exceeded. Please try again later.', 429)
                    ->withHeader('Retry-After', (string) $retryAfter);
                $rateResponse = $this->attachRateHeaders($rateResponse, $rate);
                return $this->finalize($request, $rateResponse, $token, $start);
            }

            if ($targetTable === null) {
                $exposed = array_values(array_filter(
                    array_keys($this->schemaInspector->getAllTables(false)),
                    static fn(string $t): bool => $token->allowsTable($t)
                ));
                $response = Response::json([
                    'success' => true,
                    'message' => 'Please specify a table endpoint.',
                    'tables' => $exposed,
                    'docs' => rtrim($this->config->getString('API_BASE_PATH', '/api'), '/') . '/docs',
                ]);
                $response = $this->attachRateHeaders($response, $rate);
                return $this->finalize($request, $response, $token, $start);
            }

            $subSegments = array_slice($segments, 1);
            $response = $this->crudController->handle($request, $targetTable, $subSegments, $token);
            $response = $this->attachRateHeaders($response, $rate);
            return $this->finalize($request, $response, $token, $start);
        } catch (\Throwable $e) {
            $debug = $this->config->getBool('API_DEBUG', false);
            $message = $debug ? $e->getMessage() : 'An internal server error occurred.';
            $details = $debug ? ['exception' => $e::class] : [];
            return $this->finalize($request, Response::error($message, 500, $details), $token, $start);
        }
    }

    /**
     * @return string[]
     */
    private function splitPath(string $path): array
    {
        $trimmed = trim($path, '/');
        if ($trimmed === '') {
            return [];
        }
        return array_values(array_filter(
            array_map('rawurldecode', explode('/', $trimmed)),
            static fn(string $s): bool => $s !== ''
        ));
    }

    /**
     * @param array{allowed: bool, limit: int, remaining: int, reset: int} $rate
     */
    private function attachRateHeaders(Response $response, array $rate): Response
    {
        if (!$this->config->getBool('RATE_LIMIT_ENABLED', false) || $rate['limit'] <= 0) {
            return $response;
        }

        return $response
            ->withHeader('X-RateLimit-Limit', (string) $rate['limit'])
            ->withHeader('X-RateLimit-Remaining', (string) $rate['remaining'])
            ->withHeader('X-RateLimit-Reset', (string) $rate['reset']);
    }

    private function finalize(Request $request, Response $response, ?TokenInfo $token, float $start): Response
    {
        $durationMs = (microtime(true) - $start) * 1000.0;
        $this->logger->log($request, $response->statusCode(), $token, $durationMs);
        return $this->cors->applyHeaders($request, $response);
    }
}
