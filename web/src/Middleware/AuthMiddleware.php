<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Response;
use App\Services\SessionService;

final class AuthMiddleware
{
    public function __construct(
        private readonly SessionService $sessionService
    ) {
    }

    /**
     * Attach authenticated user if a valid session cookie is present; allow guests through.
     */
    public function optional(): callable
    {
        return function (array $request, callable $next): Response {
            $resolved = $this->resolveSession($request);
            $request = $resolved['request'];

            /** @var Response $response */
            $response = $next($request);
            return $this->applyRotatedCookie($response, $resolved['rotated_token'], $resolved['cookie_options']);
        };
    }

    /**
     * Require any authenticated user (member or admin).
     */
    public function requireAuth(): callable
    {
        return function (array $request, callable $next): Response {
            $resolved = $this->resolveSession($request);
            $request = $resolved['request'];

            if ($request['user'] === null) {
                return Response::unauthorized('Authentication required. Please sign in.');
            }

            /** @var Response $response */
            $response = $next($request);
            return $this->applyRotatedCookie($response, $resolved['rotated_token'], $resolved['cookie_options']);
        };
    }

    /**
     * Require an authenticated user with a specific role (e.g. 'admin').
     */
    public function requireRole(string $requiredRole): callable
    {
        return function (array $request, callable $next) use ($requiredRole): Response {
            $resolved = $this->resolveSession($request);
            $request = $resolved['request'];

            if (!is_array($request['user'])) {
                return Response::unauthorized('Authentication required. Please sign in.');
            }

            $userRole = (string) ($request['user']['role'] ?? 'guest');
            if ($userRole !== $requiredRole) {
                return Response::forbidden(sprintf('Access denied. Role "%s" is required.', $requiredRole));
            }

            /** @var Response $response */
            $response = $next($request);
            return $this->applyRotatedCookie($response, $resolved['rotated_token'], $resolved['cookie_options']);
        };
    }

    public function requireAdmin(): callable
    {
        return $this->requireRole('admin');
    }

    /**
     * @param array<string, mixed> $request
     * @return array{
     *     request: array<string, mixed>,
     *     rotated_token: ?string,
     *     cookie_options: ?array<string, mixed>
     * }
     */
    private function resolveSession(array $request): array
    {
        // If user was already resolved earlier in the pipeline, keep it
        if (is_array($request['user'] ?? null)) {
            return [
                'request' => $request,
                'rotated_token' => null,
                'cookie_options' => null,
            ];
        }

        $cookieName = $this->sessionService->getCookieName();
        /** @var array<string, mixed> $cookies */
        $cookies = is_array($request['cookies'] ?? null) ? $request['cookies'] : [];
        $rawToken = isset($cookies[$cookieName]) && is_string($cookies[$cookieName])
            ? $cookies[$cookieName]
            : '';

        $ip = (string) ($request['ip'] ?? '127.0.0.1');
        $userAgent = (string) ($request['user_agent'] ?? '');

        if ($rawToken !== '') {
            $validated = $this->sessionService->validateAndRefresh($rawToken, $ip, $userAgent);
            if ($validated !== null) {
                $request['user'] = $validated['user'];
                $request['session'] = $validated['session'];
                $request['session_hash'] = (string) $validated['session']['token_hash'];

                return [
                    'request' => $request,
                    'rotated_token' => $validated['rotated_token'],
                    'cookie_options' => $validated['cookie_options'],
                ];
            }
        }

        $request['user'] = null;
        $request['session'] = null;
        $request['session_hash'] = hash('sha256', 'guest|' . $ip . '|' . $userAgent);

        return [
            'request' => $request,
            'rotated_token' => null,
            'cookie_options' => null,
        ];
    }

    /**
     * @param array<string, mixed>|null $cookieOptions
     */
    private function applyRotatedCookie(Response $response, ?string $rotatedToken, ?array $cookieOptions): Response
    {
        if ($rotatedToken !== null && $cookieOptions !== null) {
            return $response->withCookie($this->sessionService->getCookieName(), $rotatedToken, $cookieOptions);
        }

        return $response;
    }
}
