<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    /** @var array<string, string> */
    private array $headers;

    /** @var list<array{name: string, value: string, options: array<string, mixed>}> */
    private array $cookies = [];

    /** @var callable|null */
    private $streamEmitter = null;

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly int $statusCode,
        private readonly array $payload,
        array $headers = [],
        private readonly ?string $rawBody = null
    ) {
        $defaultHeaders = [
            'Content-Type' => 'application/json; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ];
        $this->headers = array_merge($defaultHeaders, $headers);
    }

    /**
     * @param mixed $data
     * @param array<string, mixed> $meta
     */
    public static function success(mixed $data = null, array $meta = [], int $statusCode = 200): self
    {
        return new self($statusCode, [
            'success' => true,
            'data' => $data,
            'meta' => array_merge(['timestamp' => gmdate('c')], $meta),
            'error' => null,
        ]);
    }

    /**
     * @param mixed $data
     * @param array<string, mixed> $meta
     */
    public static function created(mixed $data = null, array $meta = []): self
    {
        return self::success($data, $meta, 201);
    }

    /**
     * Return an HTML document response (used by Web PageController).
     *
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $statusCode = 200, array $headers = []): self
    {
        return new self(
            $statusCode,
            [],
            array_merge([
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-cache, private',
            ], $headers),
            $html
        );
    }

    /**
     * Return a UTF-8 BOM CSV file download response.
     *
     * @param array<string, string> $headers
     */
    public static function csv(string $csvContent, string $filename, int $statusCode = 200, array $headers = []): self
    {
        $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($filename)) ?: 'export.csv';
        $bom = "\xEF\xBB\xBF";
        $body = str_starts_with($csvContent, $bom) ? $csvContent : ($bom . $csvContent);

        return new self(
            $statusCode,
            [],
            array_merge([
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $safeFilename . '"',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ], $headers),
            $body
        );
    }

    /**
     * Return a binary response (e.g. cached book cover image).
     *
     * @param array<string, string> $headers
     */
    public static function binary(string $bytes, string $contentType, int $statusCode = 200, array $headers = []): self
    {
        return new self(
            $statusCode,
            [],
            array_merge([
                'Content-Type' => $contentType,
                'Content-Length' => (string) strlen($bytes),
                'Cache-Control' => 'public, max-age=604800',
            ], $headers),
            $bytes
        );
    }

    /**
     * Return a streaming response (e.g. Server-Sent Events for AI RAG Chat).
     *
     * @param array<string, string> $headers
     */
    public static function stream(callable $emitter, array $headers = [], int $statusCode = 200): self
    {
        $response = new self(
            $statusCode,
            [],
            array_merge([
                'Content-Type' => 'text/event-stream; charset=utf-8',
                'Cache-Control' => 'no-cache',
                'Connection' => 'keep-alive',
                'X-Accel-Buffering' => 'no',
            ], $headers),
            ''
        );
        $response->streamEmitter = $emitter;
        return $response;
    }

    /**
     * @param array<string, mixed>|null $details
     * @param array<string, mixed> $meta
     */
    public static function error(
        string $code,
        string $message,
        int $statusCode = 400,
        ?array $details = null,
        array $meta = []
    ): self {
        $errorBody = [
            'code' => $code,
            'message' => $message,
        ];
        if ($details !== null) {
            $errorBody['details'] = $details;
        }

        return new self($statusCode, [
            'success' => false,
            'data' => null,
            'meta' => array_merge(['timestamp' => gmdate('c')], $meta),
            'error' => $errorBody,
        ]);
    }

    /**
     * @param array<string, mixed> $details
     */
    public static function validationError(string $message, array $details = []): self
    {
        return self::error('VALIDATION_ERROR', $message, 422, $details === [] ? null : $details);
    }

    public static function unauthorized(string $message = 'Authentication required.'): self
    {
        return self::error('UNAUTHORIZED', $message, 401);
    }

    public static function forbidden(string $message = 'Access denied.'): self
    {
        return self::error('FORBIDDEN', $message, 403);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return self::error('NOT_FOUND', $message, 404);
    }

    public static function tooManyRequests(string $message = 'Too many requests. Please try again later.', int $retryAfter = 60): self
    {
        return self::error('RATE_LIMITED', $message, 429, ['retry_after' => $retryAfter])
            ->withHeader('Retry-After', (string) $retryAfter);
    }

    public static function serverError(string $message = 'Internal server error.', ?array $details = null): self
    {
        return self::error('INTERNAL_ERROR', $message, 500, $details);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withCookie(string $name, string $value, array $options): self
    {
        $clone = clone $this;
        $clone->cookies[] = [
            'name' => $name,
            'value' => $value,
            'options' => $options,
        ];
        return $clone;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getRawBody(): ?string
    {
        return $this->rawBody;
    }

    public function isStream(): bool
    {
        return $this->streamEmitter !== null;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /**
     * @return list<array{name: string, value: string, options: array<string, mixed>}>
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    public function toJson(): string
    {
        return (string) json_encode(
            $this->payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->statusCode);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
            foreach ($this->cookies as $cookie) {
                setcookie($cookie['name'], $cookie['value'], $cookie['options']);
            }
        }

        if ($this->streamEmitter !== null) {
            if (PHP_SAPI !== 'cli') {
                if (function_exists('apache_setenv')) {
                    @apache_setenv('no-gzip', '1');
                }
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
            }
            ($this->streamEmitter)();
            return;
        }

        if ($this->rawBody !== null) {
            echo $this->rawBody;
            return;
        }

        echo $this->toJson();
    }
}
