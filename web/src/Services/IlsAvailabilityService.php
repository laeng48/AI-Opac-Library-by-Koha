<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use PDO;

class IlsAvailabilityService
{
    private readonly string $adapter;
    private readonly string $baseUrl;
    private readonly string $apiKey;
    private readonly string $clientId;
    private readonly string $clientSecret;
    private readonly string $username;
    private readonly string $password;
    private readonly bool $verifySsl;
    private readonly int $timeoutSeconds;
    private readonly int $cacheTtlSeconds;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $pdo,
        array $config = []
    ) {
        $this->adapter = strtolower((string) ($config['adapter'] ?? Env::getString('ILS_ADAPTER', 'koha')));
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? Env::getString('ILS_BASE_URL', '')), '/');
        $this->apiKey = (string) ($config['api_key'] ?? Env::getString('ILS_API_KEY', ''));
        $this->clientId = (string) ($config['client_id'] ?? Env::getString('ILS_CLIENT_ID', ''));
        $this->clientSecret = (string) ($config['client_secret'] ?? Env::getString('ILS_CLIENT_SECRET', ''));
        $this->username = (string) ($config['username'] ?? Env::getString('ILS_USERNAME', ''));
        $this->password = (string) ($config['password'] ?? Env::getString('ILS_PASSWORD', ''));
        $this->verifySsl = isset($config['verify_ssl']) ? (bool) $config['verify_ssl'] : Env::getBool('ILS_VERIFY_SSL', true);
        $this->timeoutSeconds = max(1, isset($config['timeout_seconds']) ? (int) $config['timeout_seconds'] : Env::getInt('ILS_TIMEOUT_SECONDS', 5));
        $this->cacheTtlSeconds = max(1, isset($config['cache_ttl_seconds']) ? (int) $config['cache_ttl_seconds'] : Env::getInt('ILS_CACHE_TTL_SECONDS', 120));
    }

    /**
     * Get cached availability summary without triggering an external ILS call.
     *
     * @return array<string, mixed>|null
     */
    public function getCachedSummary(int $biblioId, ?int $now = null): ?array
    {
        $cached = $this->readCache($biblioId);
        if ($cached === null) {
            return null;
        }

        $currentTs = $now ?? time();
        $cachedTs = strtotime((string) $cached['cached_at'] . ' UTC') ?: 0;
        $isFresh = ($currentTs - $cachedTs) < $this->cacheTtlSeconds;
        $decoded = json_decode((string) $cached['status_json'], true);
        $payload = is_array($decoded) ? $decoded : [];

        return array_merge($payload, [
            'biblio_id' => $biblioId,
            'available_copies' => (int) $cached['available_copies'],
            'total_copies' => (int) $cached['total_copies'],
            'cached' => true,
            'cache_fresh' => $isFresh,
            'cached_at' => (string) $cached['cached_at'],
        ]);
    }

    /**
     * Get live or cached (120s TTL) ILS availability for a biblio record.
     *
     * @param array<string, mixed> $biblio
     * @return array<string, mixed>
     */
    public function getAvailability(array $biblio, bool $forceRefresh = false, ?int $now = null): array
    {
        $biblioId = (int) $biblio['id'];
        $currentTs = $now ?? time();

        if (!$forceRefresh) {
            $cached = $this->readCache($biblioId);
            if ($cached !== null) {
                $cachedTs = strtotime((string) $cached['cached_at'] . ' UTC') ?: 0;
                if (($currentTs - $cachedTs) < $this->cacheTtlSeconds) {
                    $decoded = json_decode((string) $cached['status_json'], true);
                    $payload = is_array($decoded) ? $decoded : [];
                    if (($payload['adapter'] ?? '') === $this->adapter) {
                        return array_merge($payload, [
                            'biblio_id' => $biblioId,
                            'available_copies' => (int) $cached['available_copies'],
                            'total_copies' => (int) $cached['total_copies'],
                            'cached' => true,
                            'cached_at' => (string) $cached['cached_at'],
                        ]);
                    }
                }
            }
        }

        $ilsId = trim((string) ($biblio['ils_biblio_id'] ?? $biblio['control_number'] ?? $biblioId));
        $live = match ($this->adapter) {
            'koha' => $this->fetchFromKoha($ilsId),
            'z3950' => $this->fetchFromZ3950($ilsId),
            'sip2' => $this->fetchFromSip2($ilsId),
            default => $this->buildDisabledResult(),
        };

        $cachedAt = gmdate('Y-m-d H:i:s', $currentTs);
        // Never cache transient upstream failures ('unavailable') for 120s so retries can succeed immediately
        if (($live['status'] ?? '') !== 'unavailable') {
            $this->writeCache(
                $biblioId,
                $live,
                (int) $live['available_copies'],
                (int) $live['total_copies'],
                $cachedAt
            );
        }

        return array_merge($live, [
            'biblio_id' => $biblioId,
            'cached' => false,
            'cached_at' => $cachedAt,
        ]);
    }

    /**
     * Fetch item availability from Koha REST API: GET /api/v1/biblios/{id}/items.
     *
     * @return array<string, mixed>
     */
    protected function fetchFromKoha(string $ilsBiblioId): array
    {
        if ($this->baseUrl === '') {
            return [
                'adapter' => 'koha',
                'status' => 'unconfigured',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => 'ILS_BASE_URL is not configured for Koha REST API.',
            ];
        }

        $apiBase = str_ends_with(strtolower($this->baseUrl), '/api/v1')
            ? $this->baseUrl
            : ($this->baseUrl . '/api/v1');
        $url = $apiBase . '/biblios/' . rawurlencode($ilsBiblioId) . '/items';

        $bearerToken = $this->resolveKohaBearerToken($apiBase);
        $response = $this->httpGetJson($url, $bearerToken);

        // If OAuth2 token expired or was revoked on Koha side, refresh once and retry
        if (!$response['ok'] && $response['status_code'] === 401 && $this->clientId !== '' && $this->clientSecret !== '') {
            $bearerToken = $this->resolveKohaBearerToken($apiBase, true);
            if ($bearerToken !== null) {
                $response = $this->httpGetJson($url, $bearerToken);
            }
        }

        if (!$response['ok'] || !is_array($response['data'])) {
            return [
                'adapter' => 'koha',
                'status' => 'unavailable',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => $response['error'] ?? 'Unable to retrieve availability from Koha.',
            ];
        }

        $libraryMap = $this->loadKohaLibraryMap($apiBase, $bearerToken);

        $items = [];
        $availableCount = 0;
        foreach ($response['data'] as $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $checkedOut = !empty($rawItem['checked_out_date']);
            $notForLoan = !empty($rawItem['not_for_loan_status']);
            $damaged = !empty($rawItem['damaged_status']);
            $lost = !empty($rawItem['lost_status']);
            $withdrawn = !empty($rawItem['withdrawn']);

            $itemStatus = 'available';
            if ($checkedOut) {
                $itemStatus = 'checked_out';
            } elseif ($lost || $withdrawn || $damaged) {
                $itemStatus = 'unavailable';
            } elseif ($notForLoan) {
                $itemStatus = 'not_for_loan';
            } else {
                $availableCount++;
            }

            $libCode = (string) ($rawItem['holding_library_id'] ?? $rawItem['home_library_id'] ?? '');
            $locCode = (string) ($rawItem['location'] ?? '');
            $libName = $libraryMap[$libCode] ?? '';

            $items[] = [
                'item_id' => $rawItem['item_id'] ?? null,
                'barcode' => (string) ($rawItem['external_id'] ?? $rawItem['barcode'] ?? ''),
                'call_number' => (string) ($rawItem['callnumber'] ?? ''),
                'library' => $libCode,
                'library_name' => $libName !== '' ? $libName : $libCode,
                'location' => $locCode,
                'uri' => (string) ($rawItem['uri'] ?? ''),
                'public_notes' => (string) ($rawItem['public_notes'] ?? ''),
                'status' => $itemStatus,
                'due_date' => $rawItem['checked_out_date'] ?? null,
            ];
        }

        $totalCopies = count($items);
        $overallStatus = $totalCopies === 0
            ? 'no_items'
            : ($availableCount > 0 ? 'available' : 'checked_out');

        return [
            'adapter' => 'koha',
            'status' => $overallStatus,
            'available_copies' => $availableCount,
            'total_copies' => $totalCopies,
            'items' => $items,
            'message' => null,
        ];
    }

    /**
     * Z39.50 / SRU HTTP gateway availability lookup.
     *
     * @return array<string, mixed>
     */
    protected function fetchFromZ3950(string $ilsBiblioId): array
    {
        if ($this->baseUrl === '') {
            return [
                'adapter' => 'z3950',
                'status' => 'unconfigured',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => 'ILS_BASE_URL (Z39.50/SRU endpoint) is not configured.',
            ];
        }

        $url = $this->baseUrl . '?version=1.1&operation=searchRetrieve&query=' . rawurlencode('rec.id=' . $ilsBiblioId);
        $response = $this->httpGetJson($url);

        if (!$response['ok']) {
            return [
                'adapter' => 'z3950',
                'status' => 'unavailable',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => $response['error'] ?? 'Z39.50 gateway unreachable.',
            ];
        }

        return [
            'adapter' => 'z3950',
            'status' => 'available',
            'available_copies' => (int) ($response['data']['available_copies'] ?? 0),
            'total_copies' => (int) ($response['data']['total_copies'] ?? 0),
            'items' => is_array($response['data']['items'] ?? null) ? $response['data']['items'] : [],
            'message' => null,
        ];
    }

    /**
     * SIP2 TCP socket item status lookup (message 17 / response 18).
     *
     * @return array<string, mixed>
     */
    protected function fetchFromSip2(string $ilsBiblioId): array
    {
        if ($this->baseUrl === '') {
            return [
                'adapter' => 'sip2',
                'status' => 'unconfigured',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => 'ILS_BASE_URL (SIP2 host:port) is not configured.',
            ];
        }

        $parsed = parse_url(str_contains($this->baseUrl, '://') ? $this->baseUrl : 'tcp://' . $this->baseUrl);
        $host = (string) ($parsed['host'] ?? '');
        $port = (int) ($parsed['port'] ?? 6001);
        if ($host === '') {
            return [
                'adapter' => 'sip2',
                'status' => 'unconfigured',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => 'Invalid SIP2 host configuration.',
            ];
        }

        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($host, $port, $errno, $errstr, (float) $this->timeoutSeconds);
        if ($socket === false) {
            return [
                'adapter' => 'sip2',
                'status' => 'unavailable',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => sprintf('SIP2 connection failed (%d): %s', $errno, $errstr),
            ];
        }

        try {
            stream_set_timeout($socket, $this->timeoutSeconds);
            $timestamp = gmdate('Ymd    His');
            $msg = '17' . $timestamp . 'AO|AB' . $ilsBiblioId . "|\r";
            fwrite($socket, $msg);
            $reply = fgets($socket, 2048);
        } finally {
            fclose($socket);
        }

        if (!is_string($reply) || !str_starts_with($reply, '18')) {
            return [
                'adapter' => 'sip2',
                'status' => 'unavailable',
                'available_copies' => 0,
                'total_copies' => 0,
                'items' => [],
                'message' => 'Invalid or empty SIP2 response.',
            ];
        }

        $circStatus = substr($reply, 2, 2);
        $isAvailable = $circStatus === '03';

        return [
            'adapter' => 'sip2',
            'status' => $isAvailable ? 'available' : 'checked_out',
            'available_copies' => $isAvailable ? 1 : 0,
            'total_copies' => 1,
            'items' => [
                [
                    'barcode' => $ilsBiblioId,
                    'status' => $isAvailable ? 'available' : 'checked_out',
                    'sip2_circulation_status' => $circStatus,
                ],
            ],
            'message' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDisabledResult(): array
    {
        return [
            'adapter' => 'disabled',
            'status' => 'unknown',
            'available_copies' => 0,
            'total_copies' => 0,
            'items' => [],
            'message' => 'Live ILS availability adapter is disabled.',
        ];
    }

    /**
     * Load Koha library_id => name map (cached locally for 5 minutes to avoid extra API calls).
     *
     * @return array<string, string>
     */
    protected function loadKohaLibraryMap(string $apiBase, ?string $bearerToken): array
    {
        if ($this->clientId === '' && $this->apiKey === '' && $this->username === '') {
            return [];
        }

        $cacheFile = rtrim(sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR
            . 'opac_koha_libraries_' . hash('sha256', $apiBase) . '.json';

        if (is_file($cacheFile)) {
            $raw = @file_get_contents($cacheFile);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && (int) ($decoded['expires_at'] ?? 0) > time() && is_array($decoded['items'] ?? null)) {
                    $map = [];
                    foreach ($decoded['items'] as $lib) {
                        if (is_array($lib) && !empty($lib['library_id'])) {
                            $map[(string) $lib['library_id']] = (string) ($lib['name'] ?? $lib['library_id']);
                        }
                    }
                    return $map;
                }
            }
        }

        $res = $this->httpGetJson($apiBase . '/libraries?_per_page=100', $bearerToken);
        if (!$res['ok'] || !is_array($res['data'])) {
            return [];
        }

        $items = [];
        $map = [];
        foreach ($res['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['library_id'] ?? ''));
            $name = trim((string) ($row['name'] ?? $id));
            if ($id !== '') {
                $resolvedName = $name !== '' ? $name : $id;
                $map[$id] = $resolvedName;
                $items[] = ['library_id' => $id, 'name' => $resolvedName];
            }
        }

        @file_put_contents($cacheFile, json_encode([
            'expires_at' => time() + 300,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE));

        return $map;
    }

    /**
     * Resolve Bearer token for Koha REST API:
     * 1. Static ILS_API_KEY if configured
     * 2. OAuth2 Client Credentials (POST /api/v1/oauth/token) when ILS_CLIENT_ID + ILS_CLIENT_SECRET are configured
     */
    protected function resolveKohaBearerToken(string $apiBase, bool $forceRefresh = false): ?string
    {
        if ($this->apiKey !== '') {
            return $this->apiKey;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            return null;
        }

        $cacheFile = rtrim(sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR
            . 'opac_koha_oauth_' . hash('sha256', $apiBase . '|' . $this->clientId) . '.json';

        if (!$forceRefresh && is_file($cacheFile)) {
            $cachedRaw = @file_get_contents($cacheFile);
            if (is_string($cachedRaw)) {
                $cached = json_decode($cachedRaw, true);
                if (
                    is_array($cached)
                    && is_string($cached['access_token'] ?? null)
                    && $cached['access_token'] !== ''
                    && (int) ($cached['expires_at'] ?? 0) > (time() + 60)
                ) {
                    return $cached['access_token'];
                }
            }
        }

        if (!extension_loaded('curl')) {
            return null;
        }

        $tokenUrl = $apiBase . '/oauth/token';
        $ch = curl_init($tokenUrl);
        if ($ch === false) {
            return null;
        }

        $postBody = http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postBody,
            CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($raw) || $code < 200 || $code >= 300) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $token = is_array($decoded) && is_string($decoded['access_token'] ?? null)
            ? trim($decoded['access_token'])
            : '';
        if ($token === '') {
            return null;
        }

        $expiresIn = max(120, (int) ($decoded['expires_in'] ?? 3600));
        @file_put_contents($cacheFile, json_encode([
            'access_token' => $token,
            'expires_at' => time() + $expiresIn,
        ]));
        @chmod($cacheFile, 0600);

        return $token;
    }

    /**
     * @return array{ok: bool, status_code: int, data: array<string, mixed>|null, error: ?string}
     */
    protected function httpGetJson(string $url, ?string $bearerToken = null): array
    {
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'ext-curl not loaded'];
        }

        $effectiveBearer = $bearerToken ?? ($this->apiKey !== '' ? $this->apiKey : null);
        $lastError = null;
        $lastCode = 0;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            if ($ch === false) {
                return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'Failed to init cURL'];
            }

            $headers = ['Accept: application/json'];
            if ($effectiveBearer !== null && $effectiveBearer !== '') {
                $headers[] = 'Authorization: Bearer ' . $effectiveBearer;
            }

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_CONNECTTIMEOUT => min(3, $this->timeoutSeconds),
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
                CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => false,
            ]);

            if (($effectiveBearer === null || $effectiveBearer === '') && $this->username !== '') {
                curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
            }

            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($errno === 0 && is_string($raw) && $code >= 200 && $code < 300) {
                $decoded = json_decode($raw, true);
                return [
                    'ok' => true,
                    'status_code' => $code,
                    'data' => is_array($decoded) ? $decoded : null,
                    'error' => null,
                ];
            }

            $lastCode = $code;
            $lastError = $errno !== 0 ? sprintf('cURL error (%d): %s', $errno, $err) : ('HTTP ' . $code);
            if ($attempt < 2 && ($errno !== 0 || $code >= 500)) {
                usleep(100_000);
                continue;
            }
            break;
        }

        return [
            'ok' => false,
            'status_code' => $lastCode,
            'data' => null,
            'error' => $lastError,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readCache(int $biblioId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT biblio_id, status_json, available_copies, total_copies, cached_at
             FROM ils_availability_cache
             WHERE biblio_id = :biblio_id
             LIMIT 1'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed> $statusData
     */
    private function writeCache(
        int $biblioId,
        array $statusData,
        int $availableCopies,
        int $totalCopies,
        string $cachedAt
    ): void {
        $json = json_encode($statusData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stmt = $this->pdo->prepare(
            'INSERT INTO ils_availability_cache (biblio_id, status_json, available_copies, total_copies, cached_at)
             VALUES (:biblio_id, :status_json, :available_copies, :total_copies, :cached_at)
             ON DUPLICATE KEY UPDATE
                status_json = VALUES(status_json),
                available_copies = VALUES(available_copies),
                total_copies = VALUES(total_copies),
                cached_at = VALUES(cached_at)'
        );
        $stmt->bindValue(':biblio_id', $biblioId, PDO::PARAM_INT);
        $stmt->bindValue(':status_json', $json === false ? '{}' : $json, PDO::PARAM_STR);
        $stmt->bindValue(':available_copies', max(0, $availableCopies), PDO::PARAM_INT);
        $stmt->bindValue(':total_copies', max(0, $totalCopies), PDO::PARAM_INT);
        $stmt->bindValue(':cached_at', $cachedAt, PDO::PARAM_STR);
        $stmt->execute();
    }
}
