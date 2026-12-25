<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Repositories\KohaSyncRepository;
use App\Services\KohaSyncService;

final class KohaSyncController
{
    public function __construct(
        private readonly KohaSyncRepository $repository,
        private readonly KohaSyncService $syncService
    ) {
    }

    /**
     * GET /api/v1/admin/koha-sync/status
     *
     * @param array<string, mixed> $request
     */
    public function status(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to view Koha sync status.');
        }

        $settings = $this->repository->getSettings();
        $latestRun = $this->repository->getLatestRun();
        $recentRuns = $this->repository->listRuns(10, 0);

        return Response::success([
            'settings' => $settings,
            'latest_run' => $latestRun,
            'koha_configured' => $this->syncService->isKohaConfigured(),
            'recent_runs' => $recentRuns['items'],
        ]);
    }

    /**
     * PATCH /api/v1/admin/koha-sync/settings
     *
     * @param array<string, mixed> $request
     */
    public function updateSettings(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to update Koha sync settings.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $current = $this->repository->getSettings();

        $errors = [];
        $updates = [];

        if (array_key_exists('sync_enabled', $body)) {
            $updates['sync_enabled'] = $this->toBinaryFlag($body['sync_enabled']);
        }

        $effectiveMode = $current['sync_mode'] ?? 'koha_rest';
        if (array_key_exists('sync_mode', $body)) {
            $mode = strtolower(trim((string) $body['sync_mode']));
            if (!in_array($mode, ['koha_rest', 'oai_pmh'], true)) {
                $errors['sync_mode'] = 'sync_mode must be either "koha_rest" or "oai_pmh".';
            } else {
                $updates['sync_mode'] = $mode;
                $effectiveMode = $mode;
            }
        }

        if (array_key_exists('oai_pmh_url', $body)) {
            $oaiUrl = trim((string) $body['oai_pmh_url']);
            if ($oaiUrl !== '') {
                $validation = $this->syncService->validateOaiPmhUrl($oaiUrl);
                if (!$validation['valid']) {
                    $errors['oai_pmh_url'] = $validation['error'] ?? 'Invalid OAI-PMH URL.';
                } else {
                    $updates['oai_pmh_url'] = $oaiUrl;
                }
            } else {
                $updates['oai_pmh_url'] = '';
            }
        }

        if (array_key_exists('oai_metadata_prefix', $body)) {
            $prefix = trim((string) $body['oai_metadata_prefix']);
            if ($prefix === '') {
                $prefix = 'marcxml';
            }
            if (preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $prefix) !== 1) {
                $errors['oai_metadata_prefix'] = 'oai_metadata_prefix must be 1-50 alphanumeric, underscore, or hyphen characters.';
            } else {
                $updates['oai_metadata_prefix'] = $prefix;
            }
        }

        if (array_key_exists('sync_interval_hours', $body)) {
            if (!is_numeric($body['sync_interval_hours'])) {
                $errors['sync_interval_hours'] = 'sync_interval_hours must be an integer between 1 and 168.';
            } else {
                $hours = (int) $body['sync_interval_hours'];
                if ($hours < 1 || $hours > 168) {
                    $errors['sync_interval_hours'] = 'sync_interval_hours must be between 1 and 168 hours.';
                } else {
                    $updates['sync_interval_hours'] = (string) $hours;
                }
            }
        }

        if (array_key_exists('auto_suppress_deleted', $body)) {
            $updates['auto_suppress_deleted'] = $this->toBinaryFlag($body['auto_suppress_deleted']);
        }

        // If switching to OAI-PMH mode with sync enabled, ensure an OAI-PMH URL is configured
        $effectiveEnabled = $updates['sync_enabled'] ?? ($current['sync_enabled'] ?? '0');
        $effectiveOaiUrl = $updates['oai_pmh_url'] ?? ($current['oai_pmh_url'] ?? '');
        if ($effectiveMode === 'oai_pmh' && $effectiveEnabled === '1' && $effectiveOaiUrl === '' && !isset($errors['oai_pmh_url'])) {
            $errors['oai_pmh_url'] = 'OAI-PMH URL is required when Auto-Sync is enabled in OAI-PMH mode.';
        }

        if ($errors !== []) {
            return Response::validationError('Invalid Koha sync settings.', $errors);
        }

        if ($updates !== []) {
            $this->repository->saveSettings($updates);
        }

        return Response::success([
            'settings' => $this->repository->getSettings(),
        ]);
    }

    /**
     * POST /api/v1/admin/koha-sync/run
     * Body: { "mode"?: "koha_rest"|"oai_pmh", "since"?: string, "dry_run"?: bool }
     *
     * @param array<string, mixed> $request
     */
    public function triggerRun(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to trigger Koha sync.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        $errors = [];

        $mode = null;
        if (isset($body['mode']) && trim((string) $body['mode']) !== '') {
            $candidate = strtolower(trim((string) $body['mode']));
            if (!in_array($candidate, ['koha_rest', 'oai_pmh'], true)) {
                $errors['mode'] = 'mode must be either "koha_rest" or "oai_pmh".';
            } else {
                $mode = $candidate;
            }
        }

        $since = null;
        if (isset($body['since']) && trim((string) $body['since']) !== '') {
            $rawSince = trim((string) $body['since']);
            if (strtotime($rawSince) === false) {
                $errors['since'] = 'since must be a valid date/time string (e.g. YYYY-MM-DD or ISO-8601).';
            } else {
                $since = $rawSince;
            }
        }

        if ($errors !== []) {
            return Response::validationError('Invalid sync trigger parameters.', $errors);
        }

        $dryRun = !empty($body['dry_run']) && $body['dry_run'] !== '0' && $body['dry_run'] !== 'false';
        $user = is_array($request['user'] ?? null) ? $request['user'] : [];
        $triggeredBy = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : null;

        $oaiPmhUrlOverride = null;
        if (isset($body['oai_pmh_url']) && trim((string) $body['oai_pmh_url']) !== '') {
            $candidateUrl = trim((string) $body['oai_pmh_url']);
            $validation = $this->syncService->validateOaiPmhUrl($candidateUrl);
            if (!$validation['valid']) {
                return Response::validationError('Invalid sync trigger parameters.', [
                    'oai_pmh_url' => $validation['error'] ?? 'Invalid OAI-PMH URL.',
                ]);
            }
            $oaiPmhUrlOverride = $candidateUrl;
        }

        // Prevent web-triggered manual sync from hitting PHP execution timeout on large catalogs
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $effectiveMode = $mode ?? ($this->repository->getSettings()['sync_mode'] ?? 'koha_rest');
        $result = $this->syncService->runSync([
            'mode' => $mode,
            'trigger_type' => 'manual',
            'triggered_by' => $triggeredBy,
            'since' => $since,
            'dry_run' => $dryRun,
            'oai_pmh_url' => $oaiPmhUrlOverride,
            'max_pages' => 5,
            'per_page' => 50,
            'max_records' => $effectiveMode === 'oai_pmh' ? 200 : 50,
        ]);

        return Response::success([
            'run' => $result['run'],
        ]);
    }

    /**
     * GET /api/v1/admin/koha-sync/runs?limit=20&offset=0
     *
     * @param array<string, mixed> $request
     */
    public function listRuns(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to view Koha sync history.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $limit = isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 20;
        $offset = isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0;

        $result = $this->repository->listRuns($limit, $offset);

        return Response::success([
            'items' => $result['items'],
            'total' => $result['total'],
        ]);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function isAdmin(array $request): bool
    {
        $user = $request['user'] ?? null;
        return is_array($user) && (($user['role'] ?? '') === 'admin');
    }

    private function toBinaryFlag(mixed $val): string
    {
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        $str = strtolower(trim((string) $val));
        return in_array($str, ['1', 'true', 'yes', 'on'], true) ? '1' : '0';
    }
}
