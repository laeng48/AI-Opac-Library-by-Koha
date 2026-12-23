<?php

declare(strict_types=1);

namespace App\Core;

use App\Config\Env;
use RuntimeException;

final class Csrf
{
    private const DEFAULT_TTL_SECONDS = 43200; // 12 hours

    private readonly string $secret;
    private readonly int $ttlSeconds;

    public function __construct(?string $secret = null, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
        $resolvedSecret = $secret ?? Env::getString('CSRF_SECRET', '');
        if ($resolvedSecret === '') {
            throw new RuntimeException('CSRF_SECRET environment variable must be configured.');
        }

        $this->secret = $resolvedSecret;
        $this->ttlSeconds = $ttlSeconds;
    }

    public function generateToken(string $context = '', ?int $now = null): string
    {
        $nonce = bin2hex(random_bytes(16));
        $timestamp = (string) ($now ?? time());
        $payload = $nonce . '|' . $timestamp;
        $signature = $this->sign($payload, $context);

        return $this->base64UrlEncode($payload . '|' . $signature);
    }

    public function validateToken(?string $token, string $context = '', ?int $now = null): bool
    {
        if ($token === null || trim($token) === '') {
            return false;
        }

        $decoded = $this->base64UrlDecode(trim($token));
        if ($decoded === null) {
            return false;
        }

        $parts = explode('|', $decoded);
        if (count($parts) !== 3) {
            return false;
        }

        [$nonce, $timestampStr, $providedSig] = $parts;
        if (!preg_match('/^[a-f0-9]{32}$/', $nonce) || !ctype_digit($timestampStr)) {
            return false;
        }

        $timestamp = (int) $timestampStr;
        $currentTime = $now ?? time();
        if ($timestamp > $currentTime + 60) {
            return false;
        }
        if (($currentTime - $timestamp) > $this->ttlSeconds) {
            return false;
        }

        $expectedSig = $this->sign($nonce . '|' . $timestampStr, $context);
        return hash_equals($expectedSig, $providedSig);
    }

    /**
     * Extract CSRF token from X-CSRF-Token header or _csrf body parameter.
     *
     * @param array<string, string> $headers Lowercase-keyed headers
     * @param array<string, mixed> $body Parsed request body
     */
    public function extractFromRequest(array $headers, array $body): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower($key) === 'x-csrf-token' && trim($value) !== '') {
                return trim($value);
            }
        }

        if (isset($body['_csrf']) && is_string($body['_csrf']) && trim($body['_csrf']) !== '') {
            return trim($body['_csrf']);
        }

        return null;
    }

    /**
     * Middleware factory enforcing CSRF token validation on state-changing HTTP methods.
     */
    public function middleware(): callable
    {
        return function (array $request, callable $next): Response {
            $method = strtoupper((string) ($request['method'] ?? 'GET'));
            if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                return $next($request);
            }

            /** @var array<string, string> $headers */
            $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];
            /** @var array<string, mixed> $body */
            $body = is_array($request['body'] ?? null) ? $request['body'] : [];

            $token = $this->extractFromRequest($headers, $body);
            if (!$this->validateToken($token)) {
                return Response::error(
                    'CSRF_INVALID',
                    'Invalid or missing CSRF token.',
                    403
                );
            }

            return $next($request);
        };
    }

    private function sign(string $payload, string $context): string
    {
        return hash_hmac('sha256', $payload . '|' . $context, $this->secret);
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): ?string
    {
        $remainder = strlen($data) % 4;
        if ($remainder !== 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
