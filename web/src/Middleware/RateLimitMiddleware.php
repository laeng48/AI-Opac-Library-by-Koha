<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Response;

final class RateLimitMiddleware
{
    private readonly string $storageDir;

    public function __construct(
        private readonly int $maxRequests = 60,
        private readonly int $windowSeconds = 60,
        private readonly string $bucket = 'default',
        ?string $storageDir = null
    ) {
        $this->storageDir = $storageDir ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'ratelimit');
    }

    public function handle(): callable
    {
        return function (array $request, callable $next): Response {
            $ip = (string) ($request['ip'] ?? '127.0.0.1');
            $userId = is_array($request['user'] ?? null) ? (string) ($request['user']['id'] ?? 'guest') : 'guest';
            $key = hash('sha256', $this->bucket . '|' . $ip . '|' . $userId);

            $check = $this->consume($key);
            if (!$check['allowed']) {
                return Response::tooManyRequests(
                    'Rate limit exceeded. Please try again later.',
                    $check['retry_after']
                )
                    ->withHeader('X-RateLimit-Limit', (string) $this->maxRequests)
                    ->withHeader('X-RateLimit-Remaining', '0')
                    ->withHeader('X-RateLimit-Reset', (string) $check['reset_at']);
            }

            /** @var Response $response */
            $response = $next($request);
            return $response
                ->withHeader('X-RateLimit-Limit', (string) $this->maxRequests)
                ->withHeader('X-RateLimit-Remaining', (string) $check['remaining'])
                ->withHeader('X-RateLimit-Reset', (string) $check['reset_at']);
        };
    }

    /**
     * @return array{allowed: bool, remaining: int, reset_at: int, retry_after: int}
     */
    public function consume(string $key, ?int $now = null): array
    {
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0750, true);
        }

        $currentTs = $now ?? time();
        $filePath = $this->storageDir . DIRECTORY_SEPARATOR . $key . '.json';
        $fp = @fopen($filePath, 'c+');

        if ($fp === false) {
            return [
                'allowed' => true,
                'remaining' => $this->maxRequests,
                'reset_at' => $currentTs + $this->windowSeconds,
                'retry_after' => 0,
            ];
        }

        try {
            flock($fp, LOCK_EX);
            $raw = stream_get_contents($fp);
            $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

            $windowStart = is_array($data) && isset($data['window_start']) ? (int) $data['window_start'] : $currentTs;
            $count = is_array($data) && isset($data['count']) ? (int) $data['count'] : 0;

            if (($currentTs - $windowStart) >= $this->windowSeconds) {
                $windowStart = $currentTs;
                $count = 0;
            }

            $resetAt = $windowStart + $this->windowSeconds;
            $retryAfter = max(1, $resetAt - $currentTs);

            if ($count >= $this->maxRequests) {
                return [
                    'allowed' => false,
                    'remaining' => 0,
                    'reset_at' => $resetAt,
                    'retry_after' => $retryAfter,
                ];
            }

            $count++;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode([
                'window_start' => $windowStart,
                'count' => $count,
            ]));
            fflush($fp);

            return [
                'allowed' => true,
                'remaining' => max(0, $this->maxRequests - $count),
                'reset_at' => $resetAt,
                'retry_after' => 0,
            ];
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }
}
