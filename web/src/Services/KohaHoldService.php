<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;

class KohaHoldService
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

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        $this->adapter = strtolower((string) ($config['adapter'] ?? Env::getString('ILS_ADAPTER', 'koha')));
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? Env::getString('ILS_BASE_URL', '')), '/');
        $this->apiKey = (string) ($config['api_key'] ?? Env::getString('ILS_API_KEY', ''));
        $this->clientId = (string) ($config['client_id'] ?? Env::getString('ILS_CLIENT_ID', ''));
        $this->clientSecret = (string) ($config['client_secret'] ?? Env::getString('ILS_CLIENT_SECRET', ''));
        $this->username = (string) ($config['username'] ?? Env::getString('ILS_USERNAME', ''));
        $this->password = (string) ($config['password'] ?? Env::getString('ILS_PASSWORD', ''));
        $this->verifySsl = isset($config['verify_ssl']) ? (bool) $config['verify_ssl'] : Env::getBool('ILS_VERIFY_SSL', true);
        $this->timeoutSeconds = max(1, isset($config['timeout_seconds']) ? (int) $config['timeout_seconds'] : Env::getInt('ILS_TIMEOUT_SECONDS', 10));
    }

    public function isConfigured(): bool
    {
        return $this->adapter === 'koha' && $this->baseUrl !== '';
    }

    /**
     * Fetch pickup libraries from Koha REST API: GET /api/v1/libraries.
     *
     * @return array{ok: bool, items: list<array{library_id: string, name: string}>, error: ?string}
     */
    public function listLibraries(bool $forceRefresh = false): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'items' => [], 'error' => 'Koha ILS adapter is not configured.'];
        }

        $apiBase = $this->resolveApiBase();
        $cacheFile = rtrim(sys_get_temp_dir(), '/\\')
            . DIRECTORY_SEPARATOR
            . 'opac_koha_libraries_' . hash('sha256', $apiBase) . '.json';

        if (!$forceRefresh && is_file($cacheFile)) {
            $raw = @file_get_contents($cacheFile);
            if (is_string($raw)) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && (int) ($decoded['expires_at'] ?? 0) > time() && is_array($decoded['items'] ?? null)) {
                    /** @var list<array{library_id: string, name: string}> $cachedItems */
                    $cachedItems = $decoded['items'];
                    return ['ok' => true, 'items' => $cachedItems, 'error' => null];
                }
            }
        }

        $res = $this->kohaRequest('GET', $apiBase . '/libraries?_per_page=100');
        if (!$res['ok'] || !is_array($res['data'])) {
            return ['ok' => false, 'items' => [], 'error' => $res['error'] ?? 'Unable to load Koha libraries.'];
        }

        $items = [];
        foreach ($res['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $libId = trim((string) ($row['library_id'] ?? ''));
            $name = trim((string) ($row['name'] ?? $libId));
            if ($libId !== '') {
                $items[] = [
                    'library_id' => $libId,
                    'name' => $name !== '' ? $name : $libId,
                ];
            }
        }

        @file_put_contents($cacheFile, json_encode([
            'expires_at' => time() + 300,
            'items' => $items,
        ], JSON_UNESCAPED_UNICODE));

        return ['ok' => true, 'items' => $items, 'error' => null];
    }

    /**
     * Fetch a single Koha patron by patron_id: GET /api/v1/patrons/{patron_id}.
     *
     * @return array{ok: bool, patron: ?array<string, mixed>, status_code: int, error: ?string}
     */
    public function getPatronById(int $patronId): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'patron' => null, 'status_code' => 503, 'error' => 'Koha ILS adapter is not configured.'];
        }
        if ($patronId <= 0) {
            return ['ok' => false, 'patron' => null, 'status_code' => 400, 'error' => 'Invalid patron_id'];
        }

        $url = $this->resolveApiBase() . '/patrons/' . $patronId;
        $res = $this->kohaRequest('GET', $url);
        if (!$res['ok'] || !is_array($res['data'])) {
            return [
                'ok' => false,
                'patron' => null,
                'status_code' => $res['status_code'],
                'error' => $res['error'] ?? 'ไม่พบข้อมูลสมาชิกในระบบ Koha',
            ];
        }

        $patron = $this->normalizePatron($res['data']);
        if ($patron['patron_id'] <= 0) {
            return ['ok' => false, 'patron' => null, 'status_code' => 404, 'error' => 'ไม่พบข้อมูลสมาชิกในระบบ Koha'];
        }

        return ['ok' => true, 'patron' => $patron, 'status_code' => $res['status_code'], 'error' => null];
    }

    /**
     * Search a Koha patron by cardnumber -> userid -> email.
     *
     * @return array{ok: bool, patron: ?array<string, mixed>, error: ?string}
     */
    public function findPatronByIdentifier(string $identifier): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'patron' => null, 'error' => 'Koha ILS adapter is not configured.'];
        }

        $clean = trim($identifier);
        if ($clean === '') {
            return ['ok' => false, 'patron' => null, 'error' => 'กรุณาระบุรหัสสมาชิกห้องสมุด (Cardnumber หรือ UserID)'];
        }

        $apiBase = $this->resolveApiBase();
        $queries = [
            ['cardnumber' => $clean],
            ['userid' => $clean],
        ];
        if (str_contains($clean, '@')) {
            $queries[] = ['email' => $clean];
        }

        $lastError = null;
        foreach ($queries as $q) {
            $url = $apiBase . '/patrons?' . http_build_query(array_merge($q, ['_per_page' => 2]));
            $res = $this->kohaRequest('GET', $url);
            if (!$res['ok']) {
                $lastError = $res['error'];
                continue;
            }
            if (is_array($res['data']) && isset($res['data'][0]) && is_array($res['data'][0])) {
                $patron = $this->normalizePatron($res['data'][0]);
                if ($patron['patron_id'] > 0) {
                    return [
                        'ok' => true,
                        'patron' => $patron,
                        'error' => null,
                    ];
                }
            }
        }

        return [
            'ok' => false,
            'patron' => null,
            'error' => $lastError ?? 'ไม่พบรหัสสมาชิกนี้ในระบบ Koha กรุณาตรวจสอบรหัสบัตรสมาชิก (Cardnumber) อีกครั้ง',
        ];
    }

    /**
     * Validate a patron's Koha password via POST /api/v1/auth/password/validation.
     *
     * @return array{ok: bool, valid: bool, error: ?string}
     */
    public function validatePatronPassword(string $identifier, string $password): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'valid' => false, 'error' => 'Koha ILS adapter is not configured.'];
        }

        $cleanId = trim($identifier);
        if ($cleanId === '' || $password === '') {
            return ['ok' => true, 'valid' => false, 'error' => 'กรุณาระบุรหัสผ่าน Koha'];
        }

        $url = $this->resolveApiBase() . '/auth/password/validation';
        $res = $this->kohaRequest('POST', $url, [
            'identifier' => $cleanId,
            'password' => $password,
        ]);

        if ($res['ok']) {
            return ['ok' => true, 'valid' => true, 'error' => null];
        }
        if (in_array($res['status_code'], [400, 401, 403], true)) {
            return ['ok' => true, 'valid' => false, 'error' => 'รหัสผ่าน Koha ไม่ถูกต้อง'];
        }

        return [
            'ok' => false,
            'valid' => false,
            'error' => $res['error'] ?? 'ไม่สามารถตรวจสอบรหัสผ่านกับระบบ Koha ได้',
        ];
    }

    /**
     * Authenticate a library member directly against Koha REST API:
     * 1) Primary: POST /api/v1/auth/password/validation (requires `edit_borrowers` on API client)
     * 2) Fallback on 403/404: GET /api/v1/public/patrons/{patron_id} with patron Basic Auth (if RESTPublicAPI + RESTBasicAuth enabled)
     *
     * @return array{ok: bool, patron: ?array<string, mixed>, service_available: bool, permission_error: ?string, error: ?string}
     */
    public function authenticatePatron(string $identifier, string $password): array
    {
        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'patron' => null,
                'service_available' => false,
                'permission_error' => null,
                'error' => 'Koha ILS adapter is not configured.',
            ];
        }

        $cleanId = trim($identifier);
        if ($cleanId === '' || $password === '') {
            return [
                'ok' => false,
                'patron' => null,
                'service_available' => true,
                'permission_error' => null,
                'error' => 'Invalid credentials.',
            ];
        }

        $url = $this->resolveApiBase() . '/auth/password/validation';
        $res = $this->kohaRequest('POST', $url, [
            'identifier' => $cleanId,
            'password' => $password,
        ]);

        if ($res['ok']) {
            $patronId = is_array($res['data']) ? (int) ($res['data']['patron_id'] ?? 0) : 0;
            if ($patronId > 0) {
                $byId = $this->getPatronById($patronId);
                if ($byId['ok'] && is_array($byId['patron'])) {
                    return [
                        'ok' => true,
                        'patron' => $byId['patron'],
                        'service_available' => true,
                        'permission_error' => null,
                        'error' => null,
                    ];
                }
            }

            $found = $this->findPatronByIdentifier($cleanId);
            if ($found['ok'] && is_array($found['patron'])) {
                return [
                    'ok' => true,
                    'patron' => $found['patron'],
                    'service_available' => true,
                    'permission_error' => null,
                    'error' => null,
                ];
            }

            return [
                'ok' => false,
                'patron' => null,
                'service_available' => true,
                'permission_error' => null,
                'error' => $found['error'] ?? 'Unable to load Koha patron profile.',
            ];
        }

        $code = (int) $res['status_code'];
        $rawErr = (string) ($res['error'] ?? '');

        // 400 or 401 -> genuinely invalid patron credentials
        if (in_array($code, [400, 401], true)) {
            return [
                'ok' => false,
                'patron' => null,
                'service_available' => true,
                'permission_error' => null,
                'error' => 'Invalid Koha credentials.',
            ];
        }

        // 403 (missing `edit_borrowers` permission on API client) or 404 -> try public Basic Auth fallback
        if (in_array($code, [403, 404], true)) {
            error_log(sprintf('[OPAC-KOHA-AUTH] /auth/password/validation returned HTTP %d: %s', $code, $rawErr));

            $found = $this->findPatronByIdentifier($cleanId);
            if (!$found['ok'] || !is_array($found['patron'])) {
                // Patron does not exist in Koha at all -> invalid credentials
                return [
                    'ok' => false,
                    'patron' => null,
                    'service_available' => true,
                    'permission_error' => null,
                    'error' => 'Invalid Koha credentials.',
                ];
            }

            $patron = $found['patron'];
            $patronId = (int) ($patron['patron_id'] ?? 0);
            $loginId = trim((string) ($patron['userid'] ?? ''));
            if ($loginId === '') {
                $loginId = $cleanId;
            }

            $basicRes = $this->kohaPatronBasicAuthCheck($patronId, $loginId, $password);
            if ($basicRes['ok']) {
                return [
                    'ok' => true,
                    'patron' => $patron,
                    'service_available' => true,
                    'permission_error' => null,
                    'error' => null,
                ];
            }
            if ((int) $basicRes['status_code'] === 401) {
                return [
                    'ok' => false,
                    'patron' => null,
                    'service_available' => true,
                    'permission_error' => null,
                    'error' => 'Invalid Koha credentials.',
                ];
            }

            return [
                'ok' => false,
                'patron' => null,
                'service_available' => false,
                'permission_error' => sprintf(
                    'บัญชี API ของ Koha ไม่มีสิทธิ์ตรวจสอบรหัสผ่านสมาชิก (HTTP %d: %s) — กรุณาเปิดสิทธิ์ borrowers -> edit_borrowers ให้บัญชี API ใน Koha หรือเปิด RESTPublicAPI + RESTBasicAuth',
                    $code,
                    $rawErr !== '' ? $rawErr : 'Forbidden'
                ),
                'error' => $rawErr !== '' ? $rawErr : 'Koha API permission denied.',
            ];
        }

        return [
            'ok' => false,
            'patron' => null,
            'service_available' => false,
            'permission_error' => null,
            'error' => $rawErr !== '' ? $rawErr : 'Koha authentication service is unavailable.',
        ];
    }

    /**
     * Fallback patron password check via GET /api/v1/public/patrons/{patron_id} using patron Basic Auth.
     *
     * @return array{ok: bool, status_code: int, data: mixed, error: ?string}
     */
    protected function kohaPatronBasicAuthCheck(int $patronId, string $loginId, string $password): array
    {
        if (!extension_loaded('curl') || $patronId <= 0) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'ext-curl not loaded'];
        }

        $url = $this->resolveApiBase() . '/public/patrons/' . $patronId;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'Failed to init cURL'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_USERPWD => $loginId . ':' . $password,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => sprintf('cURL error (%d): %s', $errno, $err)];
        }

        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if ($code >= 200 && $code < 300) {
            return ['ok' => true, 'status_code' => $code, 'data' => $decoded, 'error' => null];
        }

        $kohaMsg = 'HTTP ' . $code;
        if (is_array($decoded) && is_string($decoded['error'] ?? null) && $decoded['error'] !== '') {
            $kohaMsg = $decoded['error'];
        }

        return ['ok' => false, 'status_code' => $code, 'data' => $decoded, 'error' => $kohaMsg];
    }

    /**
     * Resolve an authenticated OPAC user (from LDAP) to their Koha patron record.
     * Priority: explicit linked koha_patron_id -> koha_cardnumber -> LDAP userid/cardnumber/email.
     *
     * @param array<string, mixed> $user
     * @return array{ok: bool, patron: ?array<string, mixed>, error: ?string}
     */
    public function resolvePatron(array $user): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'patron' => null, 'error' => 'Koha ILS adapter is not configured.'];
        }

        // 1. Explicit linked Koha patron_id takes top priority
        $linkedPatronId = isset($user['koha_patron_id']) ? (int) $user['koha_patron_id'] : 0;
        if ($linkedPatronId > 0) {
            $byId = $this->getPatronById($linkedPatronId);
            if ($byId['ok'] && is_array($byId['patron'])) {
                return [
                    'ok' => true,
                    'patron' => $byId['patron'],
                    'error' => null,
                ];
            }
        }

        $apiBase = $this->resolveApiBase();
        $linkedCard = trim((string) ($user['koha_cardnumber'] ?? ''));
        $username = trim((string) ($user['username'] ?? ''));
        $email = trim((string) ($user['email'] ?? ''));
        $shortUser = str_contains($username, '@') ? trim(explode('@', $username, 2)[0]) : $username;

        $queries = [];
        if ($linkedCard !== '') {
            $queries[] = ['cardnumber' => $linkedCard];
        }
        if ($username !== '') {
            $queries[] = ['userid' => $username];
            $queries[] = ['cardnumber' => $username];
        }
        if ($shortUser !== '' && $shortUser !== $username) {
            $queries[] = ['userid' => $shortUser];
            $queries[] = ['cardnumber' => $shortUser];
        }
        if ($email !== '') {
            $queries[] = ['email' => $email];
        }

        $lastError = null;
        foreach ($queries as $q) {
            $url = $apiBase . '/patrons?' . http_build_query(array_merge($q, ['_per_page' => 2]));
            $res = $this->kohaRequest('GET', $url);
            if (!$res['ok']) {
                $lastError = $res['error'];
                continue;
            }
            if (is_array($res['data']) && isset($res['data'][0]) && is_array($res['data'][0])) {
                $patron = $this->normalizePatron($res['data'][0]);
                if ($patron['patron_id'] > 0) {
                    return [
                        'ok' => true,
                        'patron' => $patron,
                        'error' => null,
                    ];
                }
            }
        }

        return [
            'ok' => false,
            'patron' => null,
            'error' => $lastError ?? 'ไม่พบข้อมูลสมาชิกของคุณในระบบ Koha กรุณาผูกบัญชีสมาชิกห้องสมุด (Cardnumber)',
        ];
    }

    /**
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    private function normalizePatron(array $p): array
    {
        return [
            'patron_id' => (int) ($p['patron_id'] ?? 0),
            'userid' => (string) ($p['userid'] ?? ''),
            'cardnumber' => (string) ($p['cardnumber'] ?? ''),
            'library_id' => (string) ($p['library_id'] ?? ''),
            'firstname' => (string) ($p['firstname'] ?? ''),
            'surname' => (string) ($p['surname'] ?? ''),
            'email' => (string) ($p['email'] ?? ''),
            'date_of_birth' => isset($p['date_of_birth']) && is_string($p['date_of_birth']) && trim($p['date_of_birth']) !== ''
                ? trim($p['date_of_birth'])
                : null,
        ];
    }

    /**
     * Place a hold in Koha via POST /api/v1/holds.
     *
     * @return array{ok: bool, status_code: int, hold: ?array<string, mixed>, error: ?string}
     */
    public function placeHold(
        int $patronId,
        int $kohaBiblioId,
        string $pickupLibraryId,
        ?int $itemId = null,
        ?string $notes = null,
        ?string $expirationDate = null
    ): array {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status_code' => 503, 'hold' => null, 'error' => 'Koha ILS adapter is not configured.'];
        }

        $payload = [
            'patron_id' => $patronId,
            'biblio_id' => $kohaBiblioId,
            'pickup_library_id' => $pickupLibraryId,
        ];
        if ($itemId !== null && $itemId > 0) {
            $payload['item_id'] = $itemId;
        }
        if ($notes !== null && trim($notes) !== '') {
            $payload['notes'] = mb_substr(trim($notes), 0, 500);
        }
        if ($expirationDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expirationDate) === 1) {
            $payload['expiration_date'] = $expirationDate;
        }

        $res = $this->kohaRequest('POST', $this->resolveApiBase() . '/holds', $payload);
        if (!$res['ok'] || !is_array($res['data'])) {
            return [
                'ok' => false,
                'status_code' => $res['status_code'] ?: 502,
                'hold' => null,
                'error' => $res['error'] ?? 'Koha ปฏิเสธการจองรายการนี้',
            ];
        }

        return [
            'ok' => true,
            'status_code' => $res['status_code'],
            'hold' => $this->normalizeHold($res['data']),
            'error' => null,
        ];
    }

    /**
     * List active holds for a Koha patron: GET /api/v1/holds?patron_id={id}.
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, error: ?string}
     */
    public function listPatronHolds(int $patronId): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'items' => [], 'error' => 'Koha ILS adapter is not configured.'];
        }

        $url = $this->resolveApiBase() . '/holds?' . http_build_query([
            'patron_id' => $patronId,
            '_per_page' => 100,
        ]);
        $res = $this->kohaRequest('GET', $url);
        if (!$res['ok'] || !is_array($res['data'])) {
            return ['ok' => false, 'items' => [], 'error' => $res['error'] ?? 'ไม่สามารถดึงรายการจองจาก Koha ได้'];
        }

        $items = [];
        foreach ($res['data'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $items[] = $this->normalizeHold($row);
        }

        return ['ok' => true, 'items' => $items, 'error' => null];
    }

    /**
     * Cancel a hold in Koha after verifying ownership by patron_id (prevents IDOR).
     *
     * @return array{ok: bool, status_code: int, error: ?string}
     */
    public function cancelHold(int $holdId, int $patronId): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status_code' => 503, 'error' => 'Koha ILS adapter is not configured.'];
        }

        $apiBase = $this->resolveApiBase();
        // Verify hold belongs to this patron before deleting
        $listRes = $this->listPatronHolds($patronId);
        if (!$listRes['ok']) {
            return ['ok' => false, 'status_code' => 502, 'error' => $listRes['error'] ?? 'ไม่สามารถตรวจสอบสิทธิ์รายการจองได้'];
        }

        $owned = false;
        foreach ($listRes['items'] as $h) {
            if ((int) ($h['hold_id'] ?? 0) === $holdId) {
                $owned = true;
                break;
            }
        }
        if (!$owned) {
            return ['ok' => false, 'status_code' => 404, 'error' => 'ไม่พบรายการจองนี้ในบัญชีของคุณ'];
        }

        $delRes = $this->kohaRequest('DELETE', $apiBase . '/holds/' . $holdId);
        if (!$delRes['ok']) {
            return [
                'ok' => false,
                'status_code' => $delRes['status_code'] ?: 502,
                'error' => $delRes['error'] ?? 'ไม่สามารถยกเลิกการจองใน Koha ได้',
            ];
        }

        return ['ok' => true, 'status_code' => $delRes['status_code'], 'error' => null];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeHold(array $raw): array
    {
        return [
            'hold_id' => (int) ($raw['hold_id'] ?? 0),
            'koha_biblio_id' => isset($raw['biblio_id']) ? (int) $raw['biblio_id'] : null,
            'item_id' => isset($raw['item_id']) && $raw['item_id'] !== null ? (int) $raw['item_id'] : null,
            'patron_id' => (int) ($raw['patron_id'] ?? 0),
            'pickup_library_id' => (string) ($raw['pickup_library_id'] ?? ''),
            'hold_date' => $raw['hold_date'] ?? null,
            'expiration_date' => $raw['expiration_date'] ?? null,
            'waiting_date' => $raw['waiting_date'] ?? null,
            'priority' => isset($raw['priority']) ? (int) $raw['priority'] : null,
            'status' => (string) ($raw['status'] ?? 'pending'),
            'suspended' => (bool) ($raw['suspended'] ?? false),
            'suspended_until' => $raw['suspended_until'] ?? null,
            'notes' => $raw['notes'] ?? null,
        ];
    }

    private function resolveApiBase(): string
    {
        return str_ends_with(strtolower($this->baseUrl), '/api/v1')
            ? $this->baseUrl
            : ($this->baseUrl . '/api/v1');
    }

    /**
     * @param array<string, mixed>|null $jsonBody
     * @return array{ok: bool, status_code: int, data: mixed, error: ?string}
     */
    protected function kohaRequest(string $method, string $url, ?array $jsonBody = null): array
    {
        $apiBase = $this->resolveApiBase();
        $bearer = $this->resolveKohaBearerToken($apiBase);
        $res = $this->executeHttp($method, $url, $jsonBody, $bearer);

        if (!$res['ok'] && $res['status_code'] === 401 && $this->clientId !== '' && $this->clientSecret !== '') {
            $bearer = $this->resolveKohaBearerToken($apiBase, true);
            if ($bearer !== null) {
                $res = $this->executeHttp($method, $url, $jsonBody, $bearer);
            }
        }

        return $res;
    }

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

        $ch = curl_init($apiBase . '/oauth/token');
        if ($ch === false) {
            return null;
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
            ]),
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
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
     * @param array<string, mixed>|null $jsonBody
     * @return array{ok: bool, status_code: int, data: mixed, error: ?string}
     */
    protected function executeHttp(string $method, string $url, ?array $jsonBody, ?string $bearerToken): array
    {
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'ext-curl not loaded'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => 'Failed to init cURL'];
        }

        $headers = ['Accept: application/json'];
        if ($bearerToken !== null && $bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $bearerToken;
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_CONNECTTIMEOUT => min(5, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_FOLLOWLOCATION => false,
        ];

        if ($jsonBody !== null) {
            $encoded = json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = $encoded === false ? '{}' : $encoded;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;

        if (($bearerToken === null || $bearerToken === '') && $this->username !== '') {
            $opts[CURLOPT_USERPWD] = $this->username . ':' . $this->password;
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            return ['ok' => false, 'status_code' => 0, 'data' => null, 'error' => sprintf('cURL error (%d): %s', $errno, $err)];
        }

        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if ($code >= 200 && $code < 300) {
            return ['ok' => true, 'status_code' => $code, 'data' => $decoded, 'error' => null];
        }

        // Extract human-readable Koha REST API error message
        $kohaMsg = 'HTTP ' . $code;
        if (is_array($decoded)) {
            if (is_string($decoded['error'] ?? null) && $decoded['error'] !== '') {
                $kohaMsg = $decoded['error'];
            } elseif (isset($decoded['errors'][0]['message']) && is_string($decoded['errors'][0]['message'])) {
                $kohaMsg = $decoded['errors'][0]['message'];
            }
        }

        return ['ok' => false, 'status_code' => $code, 'data' => $decoded, 'error' => $kohaMsg];
    }
}
