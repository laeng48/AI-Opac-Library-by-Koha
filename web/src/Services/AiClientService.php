<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use RuntimeException;

class AiClientService
{
    private readonly string $baseUrl;
    private readonly string $internalApiKey;
    private readonly int $defaultTimeoutSeconds;
    private readonly int $chatTimeoutSeconds;

    public function __construct(
        ?string $baseUrl = null,
        ?string $internalApiKey = null,
        ?int $defaultTimeoutSeconds = null,
        ?int $chatTimeoutSeconds = null
    ) {
        $this->baseUrl = rtrim($baseUrl ?? Env::getString('AI_SERVICE_URL', 'http://127.0.0.1:8001'), '/');
        $this->internalApiKey = $internalApiKey ?? Env::getString('INTERNAL_API_KEY', '');
        $this->defaultTimeoutSeconds = max(1, $defaultTimeoutSeconds ?? Env::getInt('AI_TIMEOUT_SECONDS', 3));
        $this->chatTimeoutSeconds = max(5, $chatTimeoutSeconds ?? Env::getInt('AI_CHAT_TIMEOUT_SECONDS', 60));
    }

    /**
     * Trigger Python AI Service MARC 21 import background pipeline.
     *
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function triggerMarcImport(int $jobId, string $storedPath, string $filename, bool $runAsync = true): array
    {
        return $this->request(
            'POST',
            '/internal/marc/import',
            [
                'job_id' => $jobId,
                'file_path' => $storedPath,
                'stored_path' => $storedPath,
                'filename' => $filename,
                'run_async' => $runAsync,
            ],
            max(10, $this->defaultTimeoutSeconds),
            2
        );
    }

    /**
     * Call Python AI Hybrid Search (Qdrant semantic + RRF fusion + personalized re-rank).
     * Respects AI_TIMEOUT_SECONDS (default 3s) for fast graceful fallback to MySQL FULLTEXT.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function hybridSearch(array $payload, ?int $timeoutSeconds = null): array
    {
        return $this->request(
            'POST',
            '/internal/search/hybrid',
            $payload,
            $timeoutSeconds ?? $this->defaultTimeoutSeconds,
            1
        );
    }

    /**
     * Proxy Server-Sent Events (SSE) stream from Python Strict RAG Chat endpoint.
     *
     * @param array<string, mixed> $payload
     * @param callable(string): void $onChunk Invoked for each raw SSE chunk received
     * @return array{ok: bool, status_code: int, error: ?string}
     */
    public function streamRagChat(array $payload, callable $onChunk, ?int $timeoutSeconds = null): array
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP ext-curl extension is required for AiClientService.');
        }

        $url = $this->baseUrl . '/internal/chat/rag';
        $timeout = max(5, $timeoutSeconds ?? $this->chatTimeoutSeconds);
        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status_code' => 0, 'error' => 'Failed to initialize cURL handle.'];
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: text/event-stream',
            'X-Internal-API-Key: ' . $this->internalApiKey,
        ];

        $httpStatus = 0;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonPayload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADERFUNCTION => static function ($chHandle, string $headerLine) use (&$httpStatus): int {
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $headerLine, $m) === 1) {
                    $httpStatus = (int) $m[1];
                }
                return strlen($headerLine);
            },
            CURLOPT_WRITEFUNCTION => static function ($chHandle, string $chunk) use ($onChunk, &$httpStatus): int {
                if ($httpStatus >= 200 && $httpStatus < 300) {
                    $onChunk($chunk);
                }
                return strlen($chunk);
            },
        ]);

        $executed = curl_exec($ch);
        $curlErrno = curl_errno($ch);
        $curlError = curl_error($ch);
        $finalStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($finalStatus === 0) {
            $finalStatus = $httpStatus;
        }

        if ($executed === false || $curlErrno !== 0) {
            return [
                'ok' => false,
                'status_code' => $finalStatus,
                'error' => sprintf('cURL error (%d): %s', $curlErrno, $curlError),
            ];
        }

        if ($finalStatus < 200 || $finalStatus >= 300) {
            return [
                'ok' => false,
                'status_code' => $finalStatus,
                'error' => 'Python AI RAG service returned HTTP ' . $finalStatus,
            ];
        }

        return [
            'ok' => true,
            'status_code' => $finalStatus,
            'error' => null,
        ];
    }

    /**
     * Online EMA update of user interest vector in Qdrant.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function updateUserVector(array $payload): array
    {
        return $this->request(
            'POST',
            '/internal/users/update-vector',
            $payload,
            min(2, $this->defaultTimeoutSeconds),
            1
        );
    }

    /**
     * Retrieve personalized book recommendations from Qdrant + LightGBM Re-ranker.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function getRecommendations(array $payload): array
    {
        return $this->request(
            'POST',
            '/internal/users/recommendations',
            $payload,
            $this->defaultTimeoutSeconds,
            1
        );
    }

    /**
     * Trigger LightGBM Re-ranker offline retraining on anonymized MySQL logs.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function triggerRetrain(array $payload): array
    {
        return $this->request(
            'POST',
            '/internal/train/reranker',
            $payload,
            max(30, $this->chatTimeoutSeconds),
            1
        );
    }

    /**
     * Check Python AI Service health endpoint.
     *
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function checkHealth(): array
    {
        return $this->request('GET', '/internal/health', null, $this->defaultTimeoutSeconds, 1);
    }

    /**
     * Get Ollama model versions, installed models, background pull status, and whitelisted service statuses.
     *
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function getSystemStatus(bool $refreshRelease = false): array
    {
        $endpoint = '/internal/system/status' . ($refreshRelease ? '?refresh=true' : '');
        return $this->request('GET', $endpoint, null, max(10, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Start a background Ollama model pull/update job.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function pullOllamaModel(array $payload): array
    {
        return $this->request('POST', '/internal/system/ollama/pull', $payload, max(10, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Poll background Ollama model pull job progress.
     *
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function getOllamaPullStatus(?string $jobId = null): array
    {
        $endpoint = '/internal/system/ollama/pull-status';
        if ($jobId !== null && $jobId !== '') {
            $endpoint .= '?job_id=' . rawurlencode($jobId);
        }
        return $this->request('GET', $endpoint, null, max(5, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Hot-switch the active LLM_MODEL in Python AI service (and optionally persist to .env).
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function switchOllamaModel(array $payload): array
    {
        return $this->request('POST', '/internal/system/ollama/switch', $payload, max(10, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Delete an unused Ollama model from the local Ollama server.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function deleteOllamaModel(array $payload): array
    {
        return $this->request('POST', '/internal/system/ollama/delete', $payload, max(15, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Schedule a delayed background restart/reload of a whitelisted systemd service.
     *
     * @param array<string, mixed> $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function triggerServiceAction(array $payload): array
    {
        return $this->request('POST', '/internal/system/services/action', $payload, max(10, $this->defaultTimeoutSeconds), 1);
    }

    /**
     * Send an authenticated internal HTTP request to the Python AI Microservice with retry & timeout.
     *
     * @param array<string, mixed>|null $payload
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    public function request(
        string $method,
        string $endpoint,
        ?array $payload = null,
        ?int $timeoutSeconds = null,
        int $maxRetries = 1
    ): array {
        if (!extension_loaded('curl')) {
            throw new RuntimeException('PHP ext-curl extension is required for AiClientService.');
        }

        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $timeout = max(1, $timeoutSeconds ?? $this->defaultTimeoutSeconds);
        $attempts = max(1, $maxRetries);

        $lastResult = [
            'ok' => false,
            'status_code' => 0,
            'data' => null,
            'error' => 'AI service request did not execute.',
        ];

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $ch = curl_init($url);
            if ($ch === false) {
                return [
                    'ok' => false,
                    'status_code' => 0,
                    'data' => null,
                    'error' => 'Failed to initialize cURL handle.',
                ];
            }

            $headers = [
                'Accept: application/json',
                'X-Internal-API-Key: ' . $this->internalApiKey,
            ];

            $upperMethod = strtoupper($method);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $upperMethod,
                CURLOPT_CONNECTTIMEOUT => min(3, $timeout),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false,
            ]);

            if ($payload !== null) {
                $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
            }

            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

            $rawResponse = curl_exec($ch);
            $curlErrno = curl_errno($ch);
            $curlError = curl_error($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($curlErrno !== 0 || !is_string($rawResponse)) {
                $lastResult = [
                    'ok' => false,
                    'status_code' => 0,
                    'data' => null,
                    'error' => sprintf('cURL error (%d): %s', $curlErrno, $curlError),
                ];
                if ($attempt < $attempts) {
                    usleep(150_000 * $attempt);
                    continue;
                }
                return $lastResult;
            }

            $decoded = json_decode($rawResponse, true);
            $data = is_array($decoded) ? $decoded : null;

            if ($statusCode >= 200 && $statusCode < 300) {
                return [
                    'ok' => true,
                    'status_code' => $statusCode,
                    'data' => $data,
                    'error' => null,
                ];
            }

            $errorMsg = is_array($data) && isset($data['detail'])
                ? (is_string($data['detail']) ? $data['detail'] : (string) json_encode($data['detail']))
                : ('HTTP ' . $statusCode);

            $lastResult = [
                'ok' => false,
                'status_code' => $statusCode,
                'data' => $data,
                'error' => $errorMsg,
            ];

            if ($statusCode >= 500 && $attempt < $attempts) {
                usleep(150_000 * $attempt);
                continue;
            }

            return $lastResult;
        }

        return $lastResult;
    }
}
