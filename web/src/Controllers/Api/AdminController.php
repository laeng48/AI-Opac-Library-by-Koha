<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Config\Database;
use App\Config\Env;
use App\Core\Response;
use App\Repositories\AnalyticsRepository;
use App\Repositories\BiblioRepository;
use App\Repositories\UserRepository;
use App\Services\AiClientService;
use App\Services\KohaHoldService;
use App\Services\LdapAuthService;
use PDO;

final class AdminController
{
    private readonly string $uploadDir;
    private readonly int $maxUploadBytes;
    private readonly ?AnalyticsRepository $analyticsRepository;

    public function __construct(
        private readonly BiblioRepository $biblioRepository,
        private readonly UserRepository $userRepository,
        private readonly AiClientService $aiClientService,
        private readonly LdapAuthService $ldapAuthService,
        private readonly ?PDO $pdo = null,
        ?string $uploadDir = null,
        ?int $maxUploadMb = null,
        ?AnalyticsRepository $analyticsRepository = null,
        private readonly ?KohaHoldService $kohaHoldService = null
    ) {
        $webRoot = dirname(__DIR__, 3);
        $defaultDir = $webRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'marc';
        $configuredDir = trim($uploadDir ?? Env::getString('MARC_UPLOAD_DIR', ''));
        if ($configuredDir === '') {
            $this->uploadDir = $defaultDir;
        } elseif ($this->isAbsolutePath($configuredDir)) {
            $this->uploadDir = $configuredDir;
        } else {
            $cleanRel = ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configuredDir), '.' . DIRECTORY_SEPARATOR);
            $this->uploadDir = $webRoot . DIRECTORY_SEPARATOR . $cleanRel;
        }
        $mb = max(1, $maxUploadMb ?? Env::getInt('MARC_MAX_UPLOAD_MB', 100));
        $this->maxUploadBytes = $mb * 1024 * 1024;
        $this->analyticsRepository = $analyticsRepository ?? ($pdo !== null ? new AnalyticsRepository($pdo) : null);
    }

    /**
     * POST /api/v1/admin/marc/upload
     *
     * @param array<string, mixed> $request
     */
    public function uploadMarc(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to upload MARC files.');
        }

        /** @var array<string, mixed> $files */
        $files = is_array($request['files'] ?? null) ? $request['files'] : [];
        $file = $files['file'] ?? null;

        if (!is_array($file)) {
            return Response::validationError('MARC file upload ("file") is required.');
        }

        $validation = $this->validateUploadedMarcFile($file);
        if (!$validation['valid']) {
            return Response::validationError($validation['error'] ?? 'Invalid MARC file.', [
                'file' => $validation['error'],
            ]);
        }

        $originalName = $validation['original_name'];
        $tmpPath = (string) $file['tmp_name'];

        if (!is_dir($this->uploadDir) && !@mkdir($this->uploadDir, 0750, true) && !is_dir($this->uploadDir)) {
            return Response::serverError('Unable to prepare MARC upload storage directory.');
        }
        $this->ensureNonExecutableStorage($this->uploadDir);

        $safeStoredFilename = sprintf(
            'marc_%s_%s.mrc',
            gmdate('Ymd_His'),
            bin2hex(random_bytes(8))
        );
        $destinationPath = rtrim($this->uploadDir, '/\\') . DIRECTORY_SEPARATOR . $safeStoredFilename;

        if (is_uploaded_file($tmpPath)) {
            if (PHP_OS_FAMILY === 'Windows') {
                // Copy instead of move on Windows so the destination inherits the upload directory's NTFS ACL
                // rather than keeping restrictive C:\Windows\Temp ACLs that block the Python AI service.
                $moved = @copy($tmpPath, $destinationPath);
                if ($moved) {
                    @unlink($tmpPath);
                }
            } else {
                $moved = @move_uploaded_file($tmpPath, $destinationPath);
            }
        } else {
            $moved = @rename($tmpPath, $destinationPath);
        }

        if (!$moved) {
            return Response::serverError('Failed to store uploaded MARC file securely.');
        }

        @chmod($destinationPath, 0644);

        $realDestination = realpath($destinationPath) ?: $destinationPath;
        $uploadedBy = (int) $request['user']['id'];

        $jobId = $this->biblioRepository->createMarcImportJob($originalName, $realDestination, $uploadedBy);
        $aiResult = $this->aiClientService->triggerMarcImport($jobId, $realDestination, $originalName);

        if (!$aiResult['ok']) {
            $this->biblioRepository->markMarcImportJobFailed(
                $jobId,
                'Failed to dispatch to AI service: ' . ($aiResult['error'] ?? 'Unknown error')
            );
        }

        $job = $this->biblioRepository->findMarcImportJobById($jobId);

        return Response::success([
            'job' => $job,
            'ai_dispatch' => [
                'accepted' => $aiResult['ok'],
                'status_code' => $aiResult['status_code'],
                'response' => $aiResult['data'],
                'error' => $aiResult['error'],
            ],
        ], [], $aiResult['ok'] ? 202 : 201);
    }

    /**
     * GET /api/v1/admin/marc/jobs
     *
     * @param array<string, mixed> $request
     */
    public function listMarcJobs(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to view MARC import jobs.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $page = max(1, (int) ($query['page'] ?? 1));
        $limit = max(1, min(100, (int) ($query['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;

        $jobs = $this->biblioRepository->listMarcImportJobs($limit, $offset);
        $total = $this->biblioRepository->countMarcImportJobs();

        return Response::success([
            'items' => $jobs,
            'pagination' => [
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'total_pages' => (int) ceil($total / $limit),
            ],
        ]);
    }

    /**
     * GET /api/v1/admin/analytics/overview
     *
     * @param array<string, mixed> $request
     */
    public function analyticsOverview(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        $repo = $this->requireAnalyticsRepository();
        $overview = $repo->getOverviewStats();
        $aiHealth = $this->aiClientService->checkHealth();
        $ldapHealth = $this->ldapAuthService->checkHealth();
        $dbOk = Database::ping($this->pdo);

        $qdrantVectors = null;
        if ($aiHealth['ok'] && is_array($aiHealth['data'])) {
            $qdrantVectors = $aiHealth['data']['qdrant_books_count']
                ?? $aiHealth['data']['books_vectors_count']
                ?? ($aiHealth['data']['vector_store']['books_count'] ?? null);
        }

        return Response::success([
            'overview' => $overview,
            'system_health' => [
                'status' => ($dbOk && $aiHealth['ok']) ? 'healthy' : 'degraded',
                'database' => ['ok' => $dbOk, 'active_biblios' => $overview['total_biblios']],
                'ai_service' => [
                    'ok' => $aiHealth['ok'],
                    'status_code' => $aiHealth['status_code'],
                    'qdrant_vectors' => $qdrantVectors,
                    'details' => $aiHealth['data'],
                    'error' => $aiHealth['error'],
                ],
                'ldap' => $ldapHealth,
                'ils' => [
                    'adapter' => Env::getString('ILS_ADAPTER', 'koha'),
                    'configured' => Env::getString('ILS_BASE_URL', '') !== '',
                ],
                'avg_latency_ms' => $overview['avg_response_time_ms'],
            ],
        ]);
    }

    /**
     * GET /api/v1/admin/analytics/ai-performance
     *
     * @param array<string, mixed> $request
     */
    public function analyticsAiPerformance(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $days = max(7, min(365, (int) ($query['days'] ?? 90)));

        $series = $this->requireAnalyticsRepository()->getAiPerformanceSeries($days);
        return Response::success($series);
    }

    /**
     * GET /api/v1/admin/analytics/zero-results (DataTables JSON or ?export=csv)
     *
     * @param array<string, mixed> $request
     */
    public function analyticsZeroResults(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $repo = $this->requireAnalyticsRepository();

        if (strtolower((string) ($query['export'] ?? '')) === 'csv') {
            $rows = $repo->getAllZeroResultQueriesForExport(5000);
            $csv = $this->buildZeroResultsCsv($rows);
            return Response::csv($csv, 'zero_result_queries.csv');
        }

        $draw = isset($query['draw']) && is_numeric($query['draw']) ? (int) $query['draw'] : 1;
        $start = max(0, (int) ($query['start'] ?? 0));
        $length = max(1, min(200, (int) ($query['length'] ?? 20)));
        $search = '';
        if (isset($query['search']) && is_array($query['search']) && is_string($query['search']['value'] ?? null)) {
            $search = trim($query['search']['value']);
        } elseif (is_string($query['q'] ?? null)) {
            $search = trim($query['q']);
        }

        $result = $repo->getZeroResultQueries($start, $length, $search);

        return Response::success([
            'draw' => $draw,
            'recordsTotal' => $result['total'],
            'recordsFiltered' => $result['filtered_total'],
            'items' => $result['items'],
        ]);
    }

    /**
     * GET /api/v1/admin/analytics/faculty-trends
     *
     * @param array<string, mixed> $request
     */
    public function analyticsFacultyTrends(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $days = max(1, min(365, (int) ($query['days'] ?? 30)));

        return Response::success($this->requireAnalyticsRepository()->getFacultyTrends($days));
    }

    /**
     * POST /api/v1/admin/ai/retrain
     *
     * @param array<string, mixed> $request
     */
    public function triggerAiRetrain(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to trigger AI retraining.');
        }

        $adminId = (int) $request['user']['id'];
        $aiRes = $this->aiClientService->triggerRetrain([
            'trigger_type' => 'manual',
            'triggered_by' => $adminId,
        ]);

        if (!$aiRes['ok']) {
            return Response::error(
                'AI_RETRAIN_FAILED',
                'Failed to trigger AI re-ranker training: ' . ($aiRes['error'] ?? 'Unknown error'),
                502
            );
        }

        return Response::success([
            'triggered' => true,
            'triggered_by' => $adminId,
            'result' => $aiRes['data'],
        ]);
    }

    /**
     * GET /api/v1/admin/users
     *
     * @param array<string, mixed> $request
     */
    public function listUsers(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $draw = isset($query['draw']) && is_numeric($query['draw']) ? (int) $query['draw'] : 1;
        $start = max(0, (int) ($query['start'] ?? 0));
        $length = max(1, min(100, (int) ($query['length'] ?? 20)));
        $search = '';
        if (isset($query['search']) && is_array($query['search']) && is_string($query['search']['value'] ?? null)) {
            $search = trim($query['search']['value']);
        } elseif (is_string($query['q'] ?? null)) {
            $search = trim($query['q']);
        }

        $result = $this->requireAnalyticsRepository()->listUsers($start, $length, $search);

        return Response::success([
            'draw' => $draw,
            'recordsTotal' => $result['total'],
            'recordsFiltered' => $result['filtered_total'],
            'items' => $result['items'],
        ]);
    }

    /**
     * PATCH /api/v1/admin/users
     *
     * @param array<string, mixed> $request
     */
    public function updateUser(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $targetUserId = isset($body['user_id']) && is_numeric($body['user_id'])
            ? (int) $body['user_id']
            : (isset($body['id']) && is_numeric($body['id']) ? (int) $body['id'] : 0);

        if ($targetUserId <= 0) {
            return Response::validationError('Valid user_id is required.');
        }

        $role = null;
        if (isset($body['role'])) {
            $rawRole = strtolower(trim((string) $body['role']));
            if (!in_array($rawRole, ['member', 'admin'], true)) {
                return Response::validationError('Role must be "member" or "admin".');
            }
            $role = $rawRole;
        }

        $isActive = null;
        if (array_key_exists('is_active', $body) && $body['is_active'] !== null) {
            $parsed = filter_var($body['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed === null) {
                return Response::validationError('is_active must be a boolean.');
            }
            $isActive = $parsed;
        }

        $hasKohaCardnumber = array_key_exists('koha_cardnumber', $body);

        if ($role === null && $isActive === null && !$hasKohaCardnumber) {
            return Response::validationError('Provide at least "role", "is_active", or "koha_cardnumber" to update.');
        }

        // Guard: prevent an admin from demoting or deactivating their own account
        $currentAdminId = (int) $request['user']['id'];
        if ($targetUserId === $currentAdminId && ($role === 'member' || $isActive === false)) {
            return Response::error(
                'SELF_MODIFICATION_BLOCKED',
                'Administrators cannot demote or deactivate their own account.',
                422
            );
        }

        $updated = null;
        if ($role !== null || $isActive !== null) {
            $updated = $this->requireAnalyticsRepository()->updateUserRoleAndStatus($targetUserId, $role, $isActive);
            if ($updated === null) {
                return Response::notFound('User not found.');
            }
        }

        if ($hasKohaCardnumber) {
            $targetUser = $updated ?? $this->userRepository->findById($targetUserId);
            if ($targetUser === null) {
                return Response::notFound('User not found.');
            }

            $rawCard = is_string($body['koha_cardnumber']) ? trim($body['koha_cardnumber']) : '';
            if ($rawCard === '') {
                $updated = $this->userRepository->unlinkKohaPatron($targetUserId);
            } else {
                if (mb_strlen($rawCard) > 100) {
                    return Response::validationError('koha_cardnumber exceeds 100 characters.');
                }
                if ($this->kohaHoldService === null || !$this->kohaHoldService->isConfigured()) {
                    return Response::error('ILS_UNAVAILABLE', 'Koha ILS adapter is not configured.', 503);
                }
                $patronRes = $this->kohaHoldService->findPatronByIdentifier($rawCard);
                if (!$patronRes['ok'] || !is_array($patronRes['patron'])) {
                    return Response::error(
                        'PATRON_NOT_FOUND',
                        $patronRes['error'] ?? 'ไม่พบรหัสสมาชิกนี้ในระบบ Koha',
                        422
                    );
                }
                $patron = $patronRes['patron'];
                $patronId = (int) $patron['patron_id'];
                $resolvedCard = trim((string) ($patron['cardnumber'] ?? ''));
                if ($resolvedCard === '') {
                    $resolvedCard = $rawCard;
                }

                $existingOwner = $this->userRepository->findByKohaPatronId($patronId);
                if ($existingOwner !== null && (int) $existingOwner['id'] !== $targetUserId) {
                    return Response::error(
                        'PATRON_ALREADY_LINKED',
                        'รหัสสมาชิก Koha นี้ถูกผูกกับผู้ใช้ "' . (string) ($existingOwner['username'] ?? '') . '" อยู่แล้ว',
                        409
                    );
                }

                $updated = $this->userRepository->linkKohaPatron($targetUserId, $patronId, $resolvedCard);
            }
        }

        return Response::success([
            'user' => $updated,
        ]);
    }

    /**
     * GET /api/v1/health
     *
     * @param array<string, mixed> $request
     */
    public function health(array $request): Response
    {
        $dbOk = Database::ping($this->pdo);
        $bibliosCount = 0;
        $usersCount = 0;

        if ($dbOk) {
            try {
                $bibliosCount = $this->biblioRepository->countActive();
                $usersCount = $this->userRepository->countUsers();
            } catch (\Throwable) {
                $dbOk = false;
            }
        }

        $aiHealth = $this->aiClientService->checkHealth();
        $ldapHealth = $this->ldapAuthService->checkHealth();

        $overallStatus = ($dbOk && $aiHealth['ok']) ? 'healthy' : 'degraded';

        return Response::success([
            'status' => $overallStatus,
            'php_version' => PHP_VERSION,
            'services' => [
                'database' => [
                    'ok' => $dbOk,
                ],
                'ai_service' => [
                    'ok' => $aiHealth['ok'],
                    'status_code' => $aiHealth['status_code'],
                    'error' => $aiHealth['error'],
                ],
                'ldap' => $ldapHealth,
            ],
            'stats' => [
                'active_biblios' => $bibliosCount,
                'total_users' => $usersCount,
            ],
        ], [], $dbOk ? 200 : 503);
    }

    /**
     * Validate uploaded MARC 21 (.mrc) file: upload status, extension, size, and 24-byte MARC leader header.
     *
     * @param array<string, mixed> $file
     * @return array{valid: bool, original_name: string, error: ?string}
     */
    public function validateUploadedMarcFile(array $file): array
    {
        $uploadErr = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadErr !== UPLOAD_ERR_OK) {
            return [
                'valid' => false,
                'original_name' => '',
                'error' => 'File upload failed with error code ' . $uploadErr . '.',
            ];
        }

        $rawName = is_string($file['name'] ?? null) ? $file['name'] : '';
        $originalName = basename(str_replace("\0", '', $rawName));
        if ($originalName === '' || str_contains($originalName, '..')) {
            return [
                'valid' => false,
                'original_name' => '',
                'error' => 'Invalid filename.',
            ];
        }

        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext !== 'mrc') {
            return [
                'valid' => false,
                'original_name' => $originalName,
                'error' => 'Only .mrc (MARC 21 binary) files are allowed.',
            ];
        }

        $tmpPath = is_string($file['tmp_name'] ?? null) ? $file['tmp_name'] : '';
        if ($tmpPath === '' || !is_file($tmpPath)) {
            return [
                'valid' => false,
                'original_name' => $originalName,
                'error' => 'Uploaded file is missing or unreadable.',
            ];
        }

        $size = filesize($tmpPath);
        if ($size === false || $size < 25) {
            return [
                'valid' => false,
                'original_name' => $originalName,
                'error' => 'MARC file is too small to contain a valid MARC 21 record.',
            ];
        }

        if ($size > $this->maxUploadBytes) {
            return [
                'valid' => false,
                'original_name' => $originalName,
                'error' => sprintf('MARC file exceeds maximum allowed size of %d MB.', (int) ($this->maxUploadBytes / (1024 * 1024))),
            ];
        }

        $headerCheck = $this->validateMarcBinaryHeader($tmpPath);
        if (!$headerCheck['valid']) {
            return [
                'valid' => false,
                'original_name' => $originalName,
                'error' => $headerCheck['error'],
            ];
        }

        return [
            'valid' => true,
            'original_name' => $originalName,
            'error' => null,
        ];
    }

    /**
     * Validate ISO 2709 / MARC 21 binary leader structure (first 24 bytes).
     *
     * @return array{valid: bool, record_length: int, error: ?string}
     */
    public function validateMarcBinaryHeader(string $filePath): array
    {
        $fp = @fopen($filePath, 'rb');
        if ($fp === false) {
            return ['valid' => false, 'record_length' => 0, 'error' => 'Unable to open uploaded file for header inspection.'];
        }

        try {
            $leader = fread($fp, 24);
        } finally {
            fclose($fp);
        }

        if (!is_string($leader) || strlen($leader) < 24) {
            return ['valid' => false, 'record_length' => 0, 'error' => 'MARC leader must be at least 24 bytes.'];
        }

        if (
            str_starts_with($leader, '<?php')
            || str_starts_with($leader, '#!')
            || str_starts_with($leader, "\x7FELF")
            || str_starts_with($leader, 'MZ')
        ) {
            return ['valid' => false, 'record_length' => 0, 'error' => 'Executable or script content is not allowed.'];
        }

        $lengthField = substr($leader, 0, 5);
        if (!ctype_digit($lengthField)) {
            return [
                'valid' => false,
                'record_length' => 0,
                'error' => 'Invalid MARC 21 binary header: first 5 bytes must be numeric record length.',
            ];
        }

        $recordLength = (int) $lengthField;
        if ($recordLength < 25) {
            return [
                'valid' => false,
                'record_length' => 0,
                'error' => 'Invalid MARC 21 leader: record length must be at least 25 bytes.',
            ];
        }

        $baseAddrField = substr($leader, 12, 5);
        if (!ctype_digit($baseAddrField)) {
            return [
                'valid' => false,
                'record_length' => 0,
                'error' => 'Invalid MARC 21 leader: base address of data (bytes 12-16) must be numeric.',
            ];
        }

        $baseAddr = (int) $baseAddrField;
        if ($baseAddr < 25 || $baseAddr >= $recordLength) {
            return [
                'valid' => false,
                'record_length' => 0,
                'error' => 'Invalid MARC 21 leader: base address of data is out of bounds.',
            ];
        }

        return [
            'valid' => true,
            'record_length' => $recordLength,
            'error' => null,
        ];
    }

    /**
     * Neutralize spreadsheet CSV formula injection (=, +, -, @, tab, CR).
     */
    public function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function buildZeroResultsCsv(array $rows): string
    {
        $fp = fopen('php://temp', 'r+b');
        if ($fp === false) {
            return "query_text,frequency,last_searched_at\r\n";
        }

        fputcsv($fp, ['query_text', 'frequency', 'last_searched_at']);
        foreach ($rows as $row) {
            fputcsv($fp, [
                $this->sanitizeCsvCell((string) ($row['query_text'] ?? '')),
                (int) ($row['frequency'] ?? 0),
                $this->sanitizeCsvCell((string) ($row['last_searched_at'] ?? '')),
            ]);
        }

        rewind($fp);
        $csv = (string) stream_get_contents($fp);
        fclose($fp);
        return $csv;
    }

    /**
     * GET /api/v1/admin/system/status
     * Returns Ollama engine version, installed models, pull job status, and whitelisted backend service statuses.
     *
     * @param array<string, mixed> $request
     */
    public function systemStatus(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to view system status.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $refresh = isset($query['refresh']) && in_array(strtolower((string) $query['refresh']), ['1', 'true', 'yes'], true);

        $aiRes = $this->aiClientService->getSystemStatus($refresh);
        if ($aiRes['ok'] && is_array($aiRes['data'])) {
            $data = $aiRes['data'];
            $data['ai_service_online'] = true;
            return Response::success($data);
        }

        // Graceful degraded payload when Python AI Service is currently restarting or offline
        return Response::success([
            'ai_service_online' => false,
            'ai_service_error' => $aiRes['error'] ?? 'Python AI service is currently unreachable.',
            'platform' => [
                'os' => PHP_OS_FAMILY,
                'release' => php_uname('r'),
                'systemd_available' => PHP_OS_FAMILY === 'Linux',
                'embedding_model' => Env::getString('EMBEDDING_MODEL', 'BAAI/bge-m3'),
                'vector_backend' => Env::getString('VECTOR_BACKEND', 'qdrant'),
            ],
            'ollama' => [
                'reachable' => false,
                'base_url' => Env::getString('LLM_BASE_URL', 'http://127.0.0.1:11434/v1'),
                'active_model' => Env::getString('LLM_MODEL', 'qwen2.5:14b-instruct'),
                'installed_version' => null,
                'latest_version' => null,
                'engine_update_available' => false,
                'models' => [],
                'error' => 'Python AI service unavailable',
            ],
            'pull_job' => null,
            'services' => [
                [
                    'key' => 'opac-ai',
                    'label' => 'Python AI Microservice (FastAPI)',
                    'unit' => 'opac-ai.service',
                    'description' => 'บริการ Hybrid Search, MARC ETL, LightGBM Re-ranker และ Strict RAG',
                    'status' => 'inactive',
                    'started_at' => null,
                    'default_action' => 'restart',
                    'allowed_actions' => ['restart'],
                    'control_supported' => false,
                    'note' => 'ไม่สามารถเชื่อมต่อ Python AI Service ได้ในขณะนี้',
                ],
            ],
            'audit_logs' => [],
        ]);
    }

    /**
     * POST /api/v1/admin/system/ollama/pull
     *
     * @param array<string, mixed> $request
     */
    public function pullOllamaModel(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to pull Ollama models.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $model = trim((string) ($body['model'] ?? ''));
        if ($model === '' || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/', $model) !== 1) {
            return Response::validationError('ชื่อโมเดล Ollama ไม่ถูกต้อง (ตัวอย่าง: qwen2.5:14b-instruct)');
        }

        $username = (string) ($request['user']['username'] ?? 'admin');
        $res = $this->aiClientService->pullOllamaModel([
            'model' => $model,
            'initiated_by' => $username,
        ]);

        if (!$res['ok']) {
            $status = $res['status_code'] === 409 ? 409 : ($res['status_code'] === 422 ? 422 : 502);
            return Response::error('OLLAMA_PULL_ERROR', $res['error'] ?? 'ไม่สามารถเริ่มดาวน์โหลดโมเดลได้', $status);
        }

        return Response::success($res['data'], [], 202);
    }

    /**
     * GET /api/v1/admin/system/ollama/pull-status
     *
     * @param array<string, mixed> $request
     */
    public function ollamaPullStatus(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $jobId = is_string($query['job_id'] ?? null) ? trim($query['job_id']) : null;

        $res = $this->aiClientService->getOllamaPullStatus($jobId);
        if (!$res['ok']) {
            return Response::error('OLLAMA_STATUS_ERROR', $res['error'] ?? 'ไม่สามารถตรวจสอบสถานะการดาวน์โหลดได้', 502);
        }

        return Response::success($res['data']);
    }

    /**
     * POST /api/v1/admin/system/ollama/switch
     *
     * @param array<string, mixed> $request
     */
    public function switchOllamaModel(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to switch the active LLM model.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $model = trim((string) ($body['model'] ?? ''));
        if ($model === '' || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/', $model) !== 1) {
            return Response::validationError('ชื่อโมเดล Ollama ไม่ถูกต้อง');
        }

        $username = (string) ($request['user']['username'] ?? 'admin');
        $res = $this->aiClientService->switchOllamaModel([
            'model' => $model,
            'persist_env' => !isset($body['persist_env']) || (bool) $body['persist_env'],
            'initiated_by' => $username,
        ]);

        if (!$res['ok']) {
            return Response::error('OLLAMA_SWITCH_ERROR', $res['error'] ?? 'ไม่สามารถสลับโมเดลได้', 502);
        }

        return Response::success($res['data']);
    }

    /**
     * POST /api/v1/admin/system/ollama/delete
     *
     * @param array<string, mixed> $request
     */
    public function deleteOllamaModel(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to delete Ollama models.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $model = trim((string) ($body['model'] ?? ''));
        if ($model === '' || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\/-]{0,127}$/', $model) !== 1) {
            return Response::validationError('ชื่อโมเดล Ollama ไม่ถูกต้อง');
        }

        $username = (string) ($request['user']['username'] ?? 'admin');
        $res = $this->aiClientService->deleteOllamaModel([
            'model' => $model,
            'initiated_by' => $username,
        ]);

        if (!$res['ok']) {
            $status = $res['status_code'] === 409 ? 409 : 502;
            return Response::error('OLLAMA_DELETE_ERROR', $res['error'] ?? 'ไม่สามารถลบโมเดลได้', $status);
        }

        return Response::success($res['data']);
    }

    /**
     * POST /api/v1/admin/system/services/action
     * Triggers a delayed background restart/reload of a strictly whitelisted systemd service.
     *
     * @param array<string, mixed> $request
     */
    public function triggerServiceAction(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to restart system services.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $service = strtolower(trim((string) ($body['service'] ?? '')));
        $action = strtolower(trim((string) ($body['action'] ?? 'restart')));

        $allowedServices = ['opac-ai', 'ollama', 'qdrant', 'php-fpm', 'nginx', 'apache2', 'mysql'];
        if (!in_array($service, $allowedServices, true)) {
            return Response::validationError('บริการที่เลือกไม่อยู่ในรายการที่อนุญาต (Whitelist)');
        }
        if (!in_array($action, ['restart', 'reload'], true)) {
            return Response::validationError('คำสั่งต้องเป็น restart หรือ reload เท่านั้น');
        }

        $username = (string) ($request['user']['username'] ?? 'admin');
        $res = $this->aiClientService->triggerServiceAction([
            'service' => $service,
            'action' => $action,
            'initiated_by' => $username,
        ]);

        if (!$res['ok']) {
            $status = $res['status_code'] === 409 ? 409 : ($res['status_code'] === 422 ? 422 : 502);
            return Response::error('SERVICE_ACTION_ERROR', $res['error'] ?? 'ไม่สามารถสั่งดำเนินการกับบริการได้', $status);
        }

        return Response::success($res['data'], [], 202);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function isAdmin(array $request): bool
    {
        return is_array($request['user'] ?? null) && (string) ($request['user']['role'] ?? '') === 'admin';
    }

    private function requireAnalyticsRepository(): AnalyticsRepository
    {
        if ($this->analyticsRepository !== null) {
            return $this->analyticsRepository;
        }
        return new AnalyticsRepository(Database::getConnection());
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (bool) preg_match('/^[a-zA-Z]:[\/\\\\]/', $path);
    }

    private function ensureNonExecutableStorage(string $dir): void
    {
        $htaccessPath = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccessPath)) {
            $rules = implode("\n", [
                'Options -Indexes -ExecCGI',
                'RemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phps .cgi .pl .py .sh',
                '<IfModule mod_authz_core.c>',
                '    Require all denied',
                '</IfModule>',
                '',
            ]);
            @file_put_contents($htaccessPath, $rules);
        }
    }
}
