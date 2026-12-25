<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Response;
use App\Services\MigrationService;
use App\Services\SystemUpdateService;

/**
 * Admin-only API Controller for WordPress-Style System Updates & DB Migrations.
 */
final class SystemUpdateController
{
    public function __construct(
        private readonly SystemUpdateService $updateService,
        private readonly MigrationService $migrationService
    ) {
    }

    /**
     * GET /api/v1/admin/system/update/status?refresh=1
     *
     * @param array<string, mixed> $request
     */
    public function status(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to view system update status.');
        }

        /** @var array<string, mixed> $query */
        $query = is_array($request['query'] ?? null) ? $request['query'] : [];
        $forceRefresh = ($query['refresh'] ?? '') === '1' || ($query['refresh'] ?? '') === 'true';

        return Response::success($this->updateService->checkForUpdates($forceRefresh));
    }

    /**
     * POST /api/v1/admin/system/update/apply
     * Body: { "confirm": true }
     *
     * @param array<string, mixed> $request
     */
    public function apply(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to apply system updates.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        if (empty($body['confirm'])) {
            return Response::validationError('Confirmation is required before applying a system update.', [
                'confirm' => 'Please confirm the update action.',
            ]);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(180);
        }

        $user = is_array($request['user'] ?? null) ? $request['user'] : [];
        $triggeredBy = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : null;

        $result = $this->updateService->applyUpdate($triggeredBy);
        if (!$result['ok']) {
            return Response::error(
                'UPDATE_FAILED',
                $result['error'] ?? 'System update failed.',
                422,
                ['update' => $result]
            );
        }

        return Response::success([
            'update' => $result,
            'status' => $this->updateService->checkForUpdates(true),
        ]);
    }

    /**
     * POST /api/v1/admin/system/update/migrate
     * Runs pending SQL files in `database/migrations/` without pulling code.
     *
     * @param array<string, mixed> $request
     */
    public function runMigrations(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to run database migrations.');
        }

        $ver = $this->updateService->getCurrentVersionInfo()['version'];
        $result = $this->migrationService->runPending($ver);

        if (!$result['ok']) {
            return Response::error(
                'MIGRATION_FAILED',
                $result['failed']['error'] ?? 'Database migration failed.',
                500,
                ['migration' => $result]
            );
        }

        return Response::success([
            'migration' => $result,
            'migrations' => $this->migrationService->getStatus($ver),
        ]);
    }

    /**
     * POST /api/v1/admin/system/update/rollback
     * Body: { "confirm": true }
     *
     * @param array<string, mixed> $request
     */
    public function rollback(array $request): Response
    {
        if (!$this->isAdmin($request)) {
            return Response::forbidden('Admin role is required to roll back system updates.');
        }

        /** @var array<string, mixed> $body */
        $body = is_array($request['body'] ?? null) ? $request['body'] : [];
        if (empty($body['confirm'])) {
            return Response::validationError('Confirmation is required before rolling back.', [
                'confirm' => 'Please confirm the rollback action.',
            ]);
        }

        $user = is_array($request['user'] ?? null) ? $request['user'] : [];
        $triggeredBy = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : null;

        $result = $this->updateService->rollbackLastUpdate($triggeredBy);
        if (!$result['ok']) {
            return Response::error('ROLLBACK_FAILED', $result['message'], 422, ['rollback' => $result]);
        }

        return Response::success([
            'rollback' => $result,
            'status' => $this->updateService->checkForUpdates(true),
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
}
