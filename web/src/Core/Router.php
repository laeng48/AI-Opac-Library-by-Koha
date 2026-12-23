<?php

declare(strict_types=1);

namespace App\Core;

use App\Config\Env;
use Throwable;

final class Router
{
    /**
     * @var list<array{
     *     method: string,
     *     pattern: string,
     *     regex: string,
     *     handler: callable,
     *     middleware: list<callable>
     * }>
     */
    private array $routes = [];

    /** @var list<callable> */
    private array $globalMiddleware = [];

    public function addGlobalMiddleware(callable $middleware): void
    {
        $this->globalMiddleware[] = $middleware;
    }

    /**
     * @param list<callable> $middleware
     */
    public function get(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->addRoute('GET', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function post(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->addRoute('POST', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function put(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->addRoute('PUT', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function patch(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->addRoute('PATCH', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function delete(string $pattern, callable $handler, array $middleware = []): void
    {
        $this->addRoute('DELETE', $pattern, $handler, $middleware);
    }

    /**
     * @param list<callable> $middleware
     */
    public function addRoute(string $method, string $pattern, callable $handler, array $middleware = []): void
    {
        $normalizedPattern = '/' . trim($pattern, '/');
        if ($normalizedPattern === '') {
            $normalizedPattern = '/';
        }

        $regex = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $normalizedPattern);
        $compiledRegex = '#^' . $regex . '$#';

        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $normalizedPattern,
            'regex' => $compiledRegex,
            'handler' => $handler,
            'middleware' => $middleware,
        ];
    }

    /**
     * Dispatch an HTTP request array and return a Response with global JSON exception handling.
     *
     * @param array<string, mixed> $request
     */
    public function dispatch(array $request): Response
    {
        try {
            $method = strtoupper((string) ($request['method'] ?? 'GET'));
            $rawPath = (string) ($request['path'] ?? '/');
            $path = '/' . trim((string) (parse_url($rawPath, PHP_URL_PATH) ?: '/'), '/');
            if ($path === '') {
                $path = '/';
            }

            $matchedRoute = null;
            $matchedParams = [];
            $allowedMethods = [];

            foreach ($this->routes as $route) {
                if (preg_match($route['regex'], $path, $matches) === 1) {
                    if ($route['method'] === $method) {
                        $matchedRoute = $route;
                        foreach ($matches as $key => $value) {
                            if (is_string($key)) {
                                $matchedParams[$key] = $value;
                            }
                        }
                        break;
                    }
                    $allowedMethods[] = $route['method'];
                }
            }

            if ($matchedRoute === null) {
                if ($allowedMethods !== []) {
                    $uniqueAllowed = array_values(array_unique($allowedMethods));
                    return Response::error(
                        'METHOD_NOT_ALLOWED',
                        'HTTP method not allowed for this endpoint.',
                        405
                    )->withHeader('Allow', implode(', ', $uniqueAllowed));
                }

                return Response::notFound('API endpoint not found.');
            }

            $request['method'] = $method;
            $request['path'] = $path;
            $request['params'] = $matchedParams;

            $middlewareStack = array_merge($this->globalMiddleware, $matchedRoute['middleware']);
            $handler = $matchedRoute['handler'];

            $pipeline = array_reduce(
                array_reverse($middlewareStack),
                static fn (callable $next, callable $mw): callable => static fn (array $req): Response => $mw($req, $next),
                static fn (array $req): Response => $handler($req)
            );

            $response = $pipeline($request);
            if (!$response instanceof Response) {
                return Response::serverError('Route handler did not return a valid Response.');
            }

            return $response;
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    /**
     * Build a normalized request array from PHP superglobals.
     *
     * @return array<string, mixed>
     */
    public static function captureRequestFromGlobals(): array
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($requestUri, PHP_URL_PATH) ?: '/');

        // Strip base path if deployed under a subdirectory (e.g. /opac/web/public)
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $scriptDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        if ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($path, $scriptDir)) {
            $path = substr($path, strlen($scriptDir)) ?: '/';
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headerName = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$headerName] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headerName = strtolower(str_replace('_', '-', $key));
                $headers[$headerName] = $value;
            }
        }

        $contentType = strtolower($headers['content-type'] ?? '');
        $body = [];
        if (str_contains($contentType, 'application/json') || str_contains($contentType, 'text/plain')) {
            $rawBody = file_get_contents('php://input');
            if (is_string($rawBody) && trim($rawBody) !== '') {
                $decoded = json_decode($rawBody, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                }
            }
        } else {
            $body = $_POST;
            if ($body === [] && in_array($method, ['PUT', 'PATCH', 'DELETE'], true)) {
                $rawBody = file_get_contents('php://input');
                if (is_string($rawBody) && trim($rawBody) !== '') {
                    $decoded = json_decode($rawBody, true);
                    if (is_array($decoded)) {
                        $body = $decoded;
                    }
                }
            }
        }

        $ip = self::resolveClientIp($headers);

        return [
            'method' => $method,
            'path' => $path,
            'query' => $_GET,
            'body' => $body,
            'headers' => $headers,
            'cookies' => $_COOKIE,
            'files' => $_FILES,
            'ip' => $ip,
            'user_agent' => $headers['user-agent'] ?? '',
            'params' => [],
            'user' => null,
            'session' => null,
        ];
    }

    private function handleException(Throwable $e): Response
    {
        error_log(sprintf(
            '[OPAC-API] Unhandled %s: %s in %s:%d',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));

        $debug = Env::getBool('APP_DEBUG', false);
        $details = null;
        if ($debug) {
            $details = [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
            ];
        }

        return Response::serverError(
            $debug ? $e->getMessage() : 'An unexpected internal error occurred.',
            $details
        );
    }

    /**
     * @param array<string, string> $headers
     */
    private static function resolveClientIp(array $headers): string
    {
        if (!empty($headers['x-forwarded-for'])) {
            $parts = explode(',', $headers['x-forwarded-for']);
            $candidate = trim($parts[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }

        $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '127.0.0.1';
    }
}
