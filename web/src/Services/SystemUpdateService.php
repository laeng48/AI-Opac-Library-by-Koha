<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Env;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use ZipArchive;

/**
 * WordPress-Style System Update Manager for AI OPAC.
 *
 * - Checks latest release from whitelisted GitHub Releases API (with 6-hour cache)
 * - Runs pre-flight checks (permissions, git/zip availability, disk space)
 * - Performs auto-backup (DB dump + git commit / manifest snapshot)
 * - Toggles Maintenance Mode (`web/storage/maintenance.flag`) during update
 * - Applies updates via Git (`fetch --tags` + `checkout`/`pull --ff-only`) or GitHub Release ZIP
 *   while strictly preserving `.env`, `web/storage/`, `data/`, and `ai-service/data/`
 * - Runs pending SQL migrations via `MigrationService`
 * - Supports rollback to previous Git commit and logs full audit history in `system_update_logs`
 */
final class SystemUpdateService
{
    private const CACHE_TTL_SECONDS = 21600; // 6 hours
    private const DEFAULT_GITHUB_REPO = 'laeng48/AI-Opac-Library-by-Koha';

    /** @var list<string> Relative paths from project root that MUST NEVER be overwritten during ZIP update */
    private const PROTECTED_PATHS = [
        '.env',
        '.git',
        'web/storage',
        'data',
        'ai-service/data',
    ];

    private readonly string $projectRoot;
    private readonly string $storageDir;
    private readonly string $cacheFile;
    private readonly string $maintenanceFlagFile;
    private readonly string $lockFile;
    private readonly string $backupBaseDir;

    /** @var (callable(string, array<int, string>): array{ok: bool, status_code: int, body: string, error: ?string})|null */
    private $httpFetcher;

    /** @var (callable(string, string): array{exit_code: int, output: string})|null */
    private $commandRunner;

    /**
     * @param (callable(string, array<int, string>): array{ok: bool, status_code: int, body: string, error: ?string})|null $httpFetcher
     * @param (callable(string, string): array{exit_code: int, output: string})|null $commandRunner
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly MigrationService $migrationService,
        ?string $projectRoot = null,
        ?callable $httpFetcher = null,
        ?callable $commandRunner = null
    ) {
        $this->projectRoot = rtrim($projectRoot ?? dirname(__DIR__, 3), '/\\');
        $this->storageDir = $this->projectRoot . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'storage';
        $this->cacheFile = $this->storageDir . DIRECTORY_SEPARATOR . 'ratelimit' . DIRECTORY_SEPARATOR . 'github_release_cache.json';
        $this->maintenanceFlagFile = $this->storageDir . DIRECTORY_SEPARATOR . 'maintenance.flag';
        $this->lockFile = $this->storageDir . DIRECTORY_SEPARATOR . 'update.lock';
        $this->backupBaseDir = $this->storageDir . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'updates';
        $this->httpFetcher = $httpFetcher;
        $this->commandRunner = $commandRunner;
    }

    /**
     * Read local `version.json`.
     *
     * @return array{version: string, released_at: string, channel: string, min_php: string, min_python: string, github_repo: string, release_notes: string}
     */
    public function getCurrentVersionInfo(): array
    {
        $versionFile = $this->projectRoot . DIRECTORY_SEPARATOR . 'version.json';
        $decoded = [];
        if (is_file($versionFile)) {
            $raw = @file_get_contents($versionFile);
            if (is_string($raw)) {
                $parsed = json_decode($raw, true);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            }
        }

        $repo = trim((string) ($decoded['github_repo'] ?? self::DEFAULT_GITHUB_REPO));
        if (preg_match('/^[a-zA-Z0-9_.-]+\/[a-zA-Z0-9_.-]+$/', $repo) !== 1) {
            $repo = self::DEFAULT_GITHUB_REPO;
        }

        return [
            'version' => ltrim(trim((string) ($decoded['version'] ?? '1.0.0')), 'vV') ?: '1.0.0',
            'released_at' => trim((string) ($decoded['released_at'] ?? '')),
            'channel' => trim((string) ($decoded['channel'] ?? 'stable')),
            'min_php' => trim((string) ($decoded['min_php'] ?? '8.1')),
            'min_python' => trim((string) ($decoded['min_python'] ?? '3.10')),
            'github_repo' => $repo,
            'release_notes' => trim((string) ($decoded['release_notes'] ?? '')),
        ];
    }

    /**
     * Check GitHub Releases API for newer versions (with 6-hour local cache).
     *
     * @return array<string, mixed>
     */
    public function checkForUpdates(bool $forceRefresh = false): array
    {
        $current = $this->getCurrentVersionInfo();
        $repo = $current['github_repo'];
        $currentVer = $current['version'];

        $releaseInfo = null;
        $fromCache = false;
        $checkError = null;

        if (!$forceRefresh && is_file($this->cacheFile)) {
            $rawCache = @file_get_contents($this->cacheFile);
            if (is_string($rawCache)) {
                $cached = json_decode($rawCache, true);
                if (
                    is_array($cached)
                    && ($cached['github_repo'] ?? '') === $repo
                    && (int) ($cached['cached_at_ts'] ?? 0) > (time() - self::CACHE_TTL_SECONDS)
                ) {
                    $releaseInfo = $cached;
                    $fromCache = true;
                }
            }
        }

        if ($releaseInfo === null) {
            $apiUrl = 'https://api.github.com/repos/' . $repo . '/releases/latest';
            $res = $this->fetchUrl($apiUrl, [
                'Accept: application/vnd.github+json',
                'User-Agent: AI-OPAC-Updater/' . $currentVer,
                'X-GitHub-Api-Version: 2022-11-28',
            ]);

            if ($res['ok']) {
                $decoded = json_decode($res['body'], true);
                if (is_array($decoded) && is_string($decoded['tag_name'] ?? null)) {
                    $tag = trim($decoded['tag_name']);
                    $latestVer = ltrim($tag, 'vV');
                    $releaseInfo = [
                        'github_repo' => $repo,
                        'has_release' => true,
                        'tag_name' => $tag,
                        'latest_version' => $latestVer,
                        'release_name' => trim((string) ($decoded['name'] ?? $tag)),
                        'release_notes' => trim((string) ($decoded['body'] ?? '')),
                        'published_at' => trim((string) ($decoded['published_at'] ?? '')),
                        'html_url' => trim((string) ($decoded['html_url'] ?? '')),
                        'zipball_url' => trim((string) ($decoded['zipball_url'] ?? '')),
                        'cached_at_ts' => time(),
                        'checked_at' => date('Y-m-d H:i:s'),
                    ];
                    $this->writeCache($releaseInfo);
                } else {
                    $checkError = 'Invalid GitHub Releases API response.';
                }
            } elseif ($res['status_code'] === 404) {
                // Repository has no published GitHub Release yet
                $releaseInfo = [
                    'github_repo' => $repo,
                    'has_release' => false,
                    'tag_name' => 'v' . $currentVer,
                    'latest_version' => $currentVer,
                    'release_name' => 'v' . $currentVer,
                    'release_notes' => $current['release_notes'],
                    'published_at' => $current['released_at'],
                    'html_url' => 'https://github.com/' . $repo . '/releases',
                    'zipball_url' => '',
                    'cached_at_ts' => time(),
                    'checked_at' => date('Y-m-d H:i:s'),
                ];
                $this->writeCache($releaseInfo);
            } else {
                $checkError = $res['error'] ?? ('GitHub API HTTP ' . $res['status_code']);
                $releaseInfo = [
                    'github_repo' => $repo,
                    'has_release' => false,
                    'tag_name' => 'v' . $currentVer,
                    'latest_version' => $currentVer,
                    'release_name' => 'v' . $currentVer,
                    'release_notes' => '',
                    'published_at' => '',
                    'html_url' => 'https://github.com/' . $repo . '/releases',
                    'zipball_url' => '',
                    'cached_at_ts' => 0,
                    'checked_at' => date('Y-m-d H:i:s'),
                ];
            }
        }

        $latestVer = (string) ($releaseInfo['latest_version'] ?? $currentVer);
        $hasRelease = (bool) ($releaseInfo['has_release'] ?? false);
        $updateAvailable = $hasRelease && version_compare($latestVer, $currentVer, '>');

        $migrations = $this->migrationService->getStatus($currentVer);
        $preflight = $this->runPreflightChecks();

        return [
            'current_version' => $currentVer,
            'current_released_at' => $current['released_at'],
            'github_repo' => $repo,
            'has_release' => $hasRelease,
            'latest_version' => $latestVer,
            'tag_name' => (string) ($releaseInfo['tag_name'] ?? ('v' . $latestVer)),
            'release_name' => (string) ($releaseInfo['release_name'] ?? ''),
            'release_notes' => (string) ($releaseInfo['release_notes'] ?? ''),
            'published_at' => (string) ($releaseInfo['published_at'] ?? ''),
            'html_url' => (string) ($releaseInfo['html_url'] ?? ('https://github.com/' . $repo . '/releases')),
            'zipball_url' => (string) ($releaseInfo['zipball_url'] ?? ''),
            'update_available' => $updateAvailable,
            'cached' => $fromCache,
            'checked_at' => (string) ($releaseInfo['checked_at'] ?? date('Y-m-d H:i:s')),
            'check_error' => $checkError,
            'maintenance_mode' => $this->isMaintenanceMode(),
            'migrations' => $migrations,
            'preflight' => $preflight,
            'recent_logs' => $this->listUpdateLogs(10),
        ];
    }

    /**
     * Validate that a download URL strictly belongs to GitHub HTTPS hosts (SSRF protection).
     */
    public function isAllowedDownloadUrl(string $url): bool
    {
        $trimmed = trim($url);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parsed = parse_url($trimmed);
        if (!is_array($parsed)) {
            return false;
        }
        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if ($scheme !== 'https') {
            return false;
        }
        return in_array($host, [
            'api.github.com',
            'github.com',
            'codeload.github.com',
            'objects.githubusercontent.com',
        ], true);
    }

    /**
     * Check server readiness for 1-click updates.
     *
     * @return array<string, mixed>
     */
    public function runPreflightChecks(): array
    {
        $hasGitDir = is_dir($this->projectRoot . DIRECTORY_SEPARATOR . '.git');
        $gitCheck = $hasGitDir ? $this->runShell('git --version', $this->projectRoot) : ['exit_code' => 1, 'output' => ''];
        $gitAvailable = $hasGitDir && $gitCheck['exit_code'] === 0;
        $zipAvailable = class_exists(ZipArchive::class);
        $rootWritable = is_writable($this->projectRoot);
        $storageWritable = is_dir($this->storageDir) ? is_writable($this->storageDir) : is_writable(dirname($this->storageDir));
        $freeBytes = @disk_free_space($this->projectRoot);
        $freeMb = is_float($freeBytes) ? (int) floor($freeBytes / (1024 * 1024)) : null;

        $recommendedMethod = 'manual';
        if ($gitAvailable && $rootWritable) {
            $recommendedMethod = 'git';
        } elseif ($zipAvailable && $rootWritable) {
            $recommendedMethod = 'zip';
        }

        return [
            'php_version' => PHP_VERSION,
            'root_writable' => $rootWritable,
            'storage_writable' => $storageWritable,
            'has_git_dir' => $hasGitDir,
            'git_available' => $gitAvailable,
            'zip_available' => $zipAvailable,
            'free_disk_mb' => $freeMb,
            'can_one_click_update' => $recommendedMethod !== 'manual',
            'recommended_method' => $recommendedMethod,
            'lock_active' => is_file($this->lockFile),
            'cli_command' => 'php web/scripts/opac_update_cli.php --apply',
        ];
    }

    /**
     * Execute full WordPress-style system update:
     * Pre-flight -> Lock -> Backup -> Maintenance Mode -> Code Update -> DB Migrations -> Cleanup.
     *
     * @return array{ok: bool, log_id: int, from_version: string, to_version: string, method: string, migrations_applied: list<array<string, mixed>>, logs: list<string>, error: ?string}
     */
    public function applyUpdate(?int $triggeredBy = null, bool $allowDirty = false): array
    {
        $check = $this->checkForUpdates(true);
        $fromVer = (string) $check['current_version'];
        $toVer = (string) $check['latest_version'];
        $tagName = (string) $check['tag_name'];
        $zipUrl = (string) $check['zipball_url'];
        $preflight = is_array($check['preflight'] ?? null) ? $check['preflight'] : $this->runPreflightChecks();
        $method = (string) ($preflight['recommended_method'] ?? 'manual');

        $this->migrationService->ensureTrackingTables($fromVer);

        $logs = [];
        $migrationsApplied = [];
        $backupPath = null;
        $prevGitCommit = null;

        if (!$preflight['can_one_click_update']) {
            $err = 'Server directory is not writable by web user. Run CLI updater: php web/scripts/opac_update_cli.php --apply';
            return [
                'ok' => false,
                'log_id' => 0,
                'from_version' => $fromVer,
                'to_version' => $toVer,
                'method' => $method,
                'migrations_applied' => [],
                'logs' => [$err],
                'error' => $err,
            ];
        }

        if (!$this->acquireLock()) {
            $err = 'Another system update is already in progress.';
            return [
                'ok' => false,
                'log_id' => 0,
                'from_version' => $fromVer,
                'to_version' => $toVer,
                'method' => $method,
                'migrations_applied' => [],
                'logs' => [$err],
                'error' => $err,
            ];
        }

        $logId = $this->createUpdateLog($fromVer, $toVer, $method, $triggeredBy);

        try {
            $logs[] = sprintf('[%s] Starting system update %s -> %s (method: %s)', date('H:i:s'), $fromVer, $toVer, $method);

            // 1. Auto-backup
            $backup = $this->createBackup($fromVer, $method);
            $backupPath = $backup['path'];
            $prevGitCommit = $backup['prev_git_commit'];
            $logs[] = '[' . date('H:i:s') . '] Backup created at: ' . $backupPath;
            if ($backup['db_dumped']) {
                $logs[] = '[' . date('H:i:s') . '] MySQL database backup completed.';
            }

            // 2. Maintenance Mode ON
            $this->enableMaintenanceMode($toVer);
            $logs[] = '[' . date('H:i:s') . '] Maintenance mode enabled.';

            // 3. Apply code update (only if a newer GitHub release is available)
            if (!empty($check['update_available'])) {
                if ($method === 'git') {
                    $this->applyGitUpdate($tagName, $allowDirty, $logs);
                } elseif ($method === 'zip') {
                    $this->applyZipUpdate($zipUrl, $logs);
                }
            } else {
                $logs[] = '[' . date('H:i:s') . '] Code is already on latest release (' . $fromVer . '); checking pending migrations.';
            }

            // 4. Run pending SQL migrations
            $newVer = $this->getCurrentVersionInfo()['version'];
            $migRes = $this->migrationService->runPending($newVer);
            $migrationsApplied = $migRes['applied'];
            if ($migrationsApplied !== []) {
                foreach ($migrationsApplied as $m) {
                    $logs[] = sprintf('[%s] Applied migration: %s (%d ms)', date('H:i:s'), $m['filename'], $m['execution_ms']);
                }
            } else {
                $logs[] = '[' . date('H:i:s') . '] Database schema is up to date (0 pending migrations).';
            }

            if (!$migRes['ok']) {
                $failName = $migRes['failed']['filename'] ?? 'unknown';
                $failErr = $migRes['failed']['error'] ?? 'Unknown SQL error';
                throw new RuntimeException(sprintf('Migration %s failed: %s', $failName, $failErr));
            }

            // 5. Clear GitHub release cache so UI reflects new state
            if (is_file($this->cacheFile)) {
                @unlink($this->cacheFile);
            }

            $logs[] = '[' . date('H:i:s') . '] System update completed successfully.';
            $this->finishUpdateLog($logId, 'completed', $backupPath, $migrationsApplied, implode("\n", $logs), null);

            return [
                'ok' => true,
                'log_id' => $logId,
                'from_version' => $fromVer,
                'to_version' => $newVer,
                'method' => $method,
                'migrations_applied' => $migrationsApplied,
                'logs' => $logs,
                'error' => null,
            ];
        } catch (Throwable $e) {
            $errMsg = $e->getMessage();
            $logs[] = '[' . date('H:i:s') . '] ERROR: ' . $errMsg;

            // Automatic rollback for Git mode if code was moved
            if ($method === 'git' && is_string($prevGitCommit) && $prevGitCommit !== '') {
                $rb = $this->runShell('git checkout ' . escapeshellarg($prevGitCommit), $this->projectRoot);
                $logs[] = $rb['exit_code'] === 0
                    ? '[' . date('H:i:s') . '] Auto-rollback to commit ' . substr($prevGitCommit, 0, 8) . ' succeeded.'
                    : '[' . date('H:i:s') . '] Auto-rollback failed: ' . trim($rb['output']);
            }

            $this->finishUpdateLog($logId, 'failed', $backupPath, $migrationsApplied, implode("\n", $logs), $errMsg);

            return [
                'ok' => false,
                'log_id' => $logId,
                'from_version' => $fromVer,
                'to_version' => $toVer,
                'method' => $method,
                'migrations_applied' => $migrationsApplied,
                'logs' => $logs,
                'error' => $errMsg,
            ];
        } finally {
            $this->disableMaintenanceMode();
            $this->releaseLock();
        }
    }

    /**
     * Roll back code to the previous Git commit recorded in the latest update backup manifest.
     *
     * @return array{ok: bool, restored_commit: ?string, message: string}
     */
    public function rollbackLastUpdate(?int $triggeredBy = null): array
    {
        $logs = $this->listUpdateLogs(5);
        $targetBackup = null;
        foreach ($logs as $row) {
            if (!empty($row['backup_path']) && is_dir((string) $row['backup_path'])) {
                $targetBackup = (string) $row['backup_path'];
                break;
            }
        }

        if ($targetBackup === null) {
            return ['ok' => false, 'restored_commit' => null, 'message' => 'No backup snapshot found for rollback.'];
        }

        $manifestFile = $targetBackup . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($manifestFile)) {
            return ['ok' => false, 'restored_commit' => null, 'message' => 'Backup manifest.json not found.'];
        }

        $manifest = json_decode((string) @file_get_contents($manifestFile), true);
        $prevCommit = is_array($manifest) ? trim((string) ($manifest['prev_git_commit'] ?? '')) : '';
        if ($prevCommit === '' || preg_match('/^[0-9a-f]{7,40}$/i', $prevCommit) !== 1) {
            return ['ok' => false, 'restored_commit' => null, 'message' => 'No valid Git commit recorded in backup manifest.'];
        }

        $fromVer = $this->getCurrentVersionInfo()['version'];
        $logId = $this->createUpdateLog($fromVer, (string) ($manifest['from_version'] ?? 'rollback'), 'rollback', $triggeredBy);
        $res = $this->runShell('git checkout ' . escapeshellarg($prevCommit), $this->projectRoot);

        if ($res['exit_code'] !== 0) {
            $this->finishUpdateLog($logId, 'failed', $targetBackup, [], $res['output'], 'Git rollback failed.');
            return ['ok' => false, 'restored_commit' => null, 'message' => 'Git rollback failed: ' . trim($res['output'])];
        }

        if (is_file($this->cacheFile)) {
            @unlink($this->cacheFile);
        }

        $this->finishUpdateLog($logId, 'rolled_back', $targetBackup, [], 'Restored commit ' . $prevCommit, null);
        return [
            'ok' => true,
            'restored_commit' => $prevCommit,
            'message' => 'Rolled back successfully to commit ' . substr($prevCommit, 0, 8),
        ];
    }

    /**
     * List recent system update audit logs.
     *
     * @return list<array<string, mixed>>
     */
    public function listUpdateLogs(int $limit = 15): array
    {
        try {
            $this->migrationService->ensureTrackingTables($this->getCurrentVersionInfo()['version']);
            $safeLimit = max(1, min(50, $limit));
            $stmt = $this->pdo->prepare(
                'SELECT id, from_version, to_version, update_method, status, backup_path,
                        migrations_applied, log_output, error_message, triggered_by,
                        started_at, finished_at
                 FROM system_update_logs
                 ORDER BY id DESC
                 LIMIT :lim'
            );
            $stmt->bindValue(':lim', $safeLimit, PDO::PARAM_INT);
            $stmt->execute();

            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as &$r) {
                $r['id'] = (int) ($r['id'] ?? 0);
                if (isset($r['migrations_applied']) && is_string($r['migrations_applied'])) {
                    $dec = json_decode($r['migrations_applied'], true);
                    $r['migrations_applied'] = is_array($dec) ? $dec : [];
                }
            }
            unset($r);
            return $rows;
        } catch (Throwable) {
            return [];
        }
    }

    public function isMaintenanceMode(): bool
    {
        return is_file($this->maintenanceFlagFile);
    }

    public function enableMaintenanceMode(string $targetVersion = ''): void
    {
        $dir = dirname($this->maintenanceFlagFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->maintenanceFlagFile, json_encode([
            'enabled_at' => date('c'),
            'target_version' => $targetVersion,
            'reason' => 'System update in progress',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function disableMaintenanceMode(): void
    {
        if (is_file($this->maintenanceFlagFile)) {
            @unlink($this->maintenanceFlagFile);
        }
    }

    /**
     * @param list<string> $logs
     */
    private function applyGitUpdate(string $tagName, bool $allowDirty, array &$logs): void
    {
        if (preg_match('/^[a-zA-Z0-9._\/-]{1,80}$/', $tagName) !== 1) {
            throw new RuntimeException('Invalid Git release tag name.');
        }

        if (!$allowDirty) {
            $status = $this->runShell('git status --porcelain', $this->projectRoot);
            if ($status['exit_code'] === 0 && trim($status['output']) !== '') {
                throw new RuntimeException('Working tree has uncommitted local changes. Commit or stash them before updating via Git.');
            }
        }

        $fetch = $this->runShell('git fetch --tags origin', $this->projectRoot);
        $logs[] = '[' . date('H:i:s') . '] git fetch --tags origin (exit ' . $fetch['exit_code'] . ')';
        if ($fetch['exit_code'] !== 0) {
            throw new RuntimeException('git fetch failed: ' . trim($fetch['output']));
        }

        $checkout = $this->runShell('git checkout ' . escapeshellarg($tagName), $this->projectRoot);
        $logs[] = '[' . date('H:i:s') . '] git checkout ' . $tagName . ' (exit ' . $checkout['exit_code'] . ')';
        if ($checkout['exit_code'] !== 0) {
            throw new RuntimeException('git checkout failed: ' . trim($checkout['output']));
        }
    }

    /**
     * @param list<string> $logs
     */
    private function applyZipUpdate(string $zipUrl, array &$logs): void
    {
        if (!$this->isAllowedDownloadUrl($zipUrl)) {
            throw new RuntimeException('Release ZIP URL is missing or not on an allowed GitHub host.');
        }
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is required for ZIP updates.');
        }

        $res = $this->fetchUrl($zipUrl, [
            'User-Agent: AI-OPAC-Updater/' . $this->getCurrentVersionInfo()['version'],
        ], true);
        if (!$res['ok'] || $res['body'] === '') {
            throw new RuntimeException('Failed to download release ZIP: ' . ($res['error'] ?? ('HTTP ' . $res['status_code'])));
        }

        $tmpDir = $this->storageDir . DIRECTORY_SEPARATOR . 'tmp_update_' . bin2hex(random_bytes(6));
        @mkdir($tmpDir, 0775, true);
        $zipFile = $tmpDir . DIRECTORY_SEPARATOR . 'release.zip';
        file_put_contents($zipFile, $res['body']);

        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true) {
            $this->removeDirRecursive($tmpDir);
            throw new RuntimeException('Unable to open downloaded release ZIP archive.');
        }

        $extractDir = $tmpDir . DIRECTORY_SEPARATOR . 'extracted';
        @mkdir($extractDir, 0775, true);
        $zip->extractTo($extractDir);
        $zip->close();

        // GitHub zipballs wrap files inside a single top-level directory
        $entries = array_values(array_diff(@scandir($extractDir) ?: [], ['.', '..']));
        $sourceRoot = (count($entries) === 1 && is_dir($extractDir . DIRECTORY_SEPARATOR . $entries[0]))
            ? ($extractDir . DIRECTORY_SEPARATOR . $entries[0])
            : $extractDir;

        $copiedCount = $this->copyTreePreservingProtected($sourceRoot, $this->projectRoot);
        $this->removeDirRecursive($tmpDir);
        $logs[] = sprintf('[%s] Extracted and updated %d files from release ZIP (protected paths preserved).', date('H:i:s'), $copiedCount);
    }

    private function copyTreePreservingProtected(string $sourceRoot, string $destRoot): int
    {
        $count = 0;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            $rel = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($sourceRoot))), '/');
            if ($rel === '' || $this->isProtectedRelativePath($rel)) {
                continue;
            }
            $targetPath = $destRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if ($item->isDir()) {
                if (!is_dir($targetPath)) {
                    @mkdir($targetPath, 0775, true);
                }
            } else {
                $parent = dirname($targetPath);
                if (!is_dir($parent)) {
                    @mkdir($parent, 0775, true);
                }
                if (@copy($item->getPathname(), $targetPath)) {
                    $count++;
                }
            }
        }
        return $count;
    }

    public function isProtectedRelativePath(string $relativePath): bool
    {
        $norm = ltrim(str_replace('\\', '/', trim($relativePath)), '/');
        foreach (self::PROTECTED_PATHS as $protected) {
            if ($norm === $protected || str_starts_with($norm, $protected . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{path: string, prev_git_commit: ?string, db_dumped: bool}
     */
    private function createBackup(string $fromVer, string $method): array
    {
        $stamp = date('Ymd_His');
        $safeVer = preg_replace('/[^a-zA-Z0-9._-]/', '_', $fromVer) ?: 'unknown';
        $dir = $this->backupBaseDir . DIRECTORY_SEPARATOR . 'backup_' . $stamp . '_v' . $safeVer;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $prevCommit = null;
        if ($method === 'git') {
            $rev = $this->runShell('git rev-parse HEAD', $this->projectRoot);
            if ($rev['exit_code'] === 0) {
                $prevCommit = trim($rev['output']);
            }
        }

        // Best-effort MySQL dump if mysqldump is available and DB is MySQL
        $dbDumped = false;
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql' && $this->commandRunner === null) {
            $dbHost = Env::getString('DB_HOST', '127.0.0.1');
            $dbPort = (string) Env::getInt('DB_PORT', 3306);
            $dbName = Env::getString('DB_NAME', '');
            $dbUser = Env::getString('DB_USER', '');
            $dbPass = Env::getString('DB_PASS', '');
            if ($dbName !== '' && $dbUser !== '') {
                $dumpFile = $dir . DIRECTORY_SEPARATOR . 'db_backup.sql';
                $cmd = sprintf(
                    'mysqldump --single-transaction --quick -h %s -P %s -u %s %s %s > %s',
                    escapeshellarg($dbHost),
                    escapeshellarg($dbPort),
                    escapeshellarg($dbUser),
                    $dbPass !== '' ? ('-p' . escapeshellarg($dbPass)) : '',
                    escapeshellarg($dbName),
                    escapeshellarg($dumpFile)
                );
                $res = $this->runShell($cmd, $dir);
                $dbDumped = $res['exit_code'] === 0 && is_file($dumpFile) && filesize($dumpFile) > 0;
                if (!$dbDumped && is_file($dumpFile)) {
                    @unlink($dumpFile);
                }
            }
        }

        @file_put_contents($dir . DIRECTORY_SEPARATOR . 'manifest.json', json_encode([
            'created_at' => date('c'),
            'from_version' => $fromVer,
            'method' => $method,
            'prev_git_commit' => $prevCommit,
            'db_dumped' => $dbDumped,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return [
            'path' => $dir,
            'prev_git_commit' => $prevCommit,
            'db_dumped' => $dbDumped,
        ];
    }

    private function createUpdateLog(string $fromVer, string $toVer, string $method, ?int $triggeredBy): int
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO system_update_logs
                (from_version, to_version, update_method, status, triggered_by, started_at)
             VALUES
                (:from_version, :to_version, :update_method, :status, :triggered_by, :started_at)'
        );
        $stmt->bindValue(':from_version', $fromVer, PDO::PARAM_STR);
        $stmt->bindValue(':to_version', $toVer, PDO::PARAM_STR);
        $stmt->bindValue(':update_method', $method, PDO::PARAM_STR);
        $stmt->bindValue(':status', 'running', PDO::PARAM_STR);
        if ($triggeredBy !== null && $triggeredBy > 0) {
            $stmt->bindValue(':triggered_by', $triggeredBy, PDO::PARAM_INT);
        } else {
            $stmt->bindValue(':triggered_by', null, PDO::PARAM_NULL);
        }
        $stmt->bindValue(':started_at', $now, PDO::PARAM_STR);
        $stmt->execute();

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<array<string, mixed>> $migrationsApplied
     */
    private function finishUpdateLog(
        int $logId,
        string $status,
        ?string $backupPath,
        array $migrationsApplied,
        string $logOutput,
        ?string $errorMessage
    ): void {
        $now = date('Y-m-d H:i:s');
        $migJson = json_encode($migrationsApplied, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $stmt = $this->pdo->prepare(
            'UPDATE system_update_logs
             SET status = :status,
                 backup_path = :backup_path,
                 migrations_applied = :migrations_applied,
                 log_output = :log_output,
                 error_message = :error_message,
                 finished_at = :finished_at
             WHERE id = :id'
        );
        $stmt->bindValue(':status', $status, PDO::PARAM_STR);
        $stmt->bindValue(':backup_path', $backupPath, $backupPath !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':migrations_applied', is_string($migJson) ? $migJson : '[]', PDO::PARAM_STR);
        $stmt->bindValue(':log_output', $logOutput, PDO::PARAM_STR);
        $stmt->bindValue(':error_message', $errorMessage, $errorMessage !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':finished_at', $now, PDO::PARAM_STR);
        $stmt->bindValue(':id', $logId, PDO::PARAM_INT);
        $stmt->execute();
    }

    private function acquireLock(): bool
    {
        if (is_file($this->lockFile)) {
            $mtime = @filemtime($this->lockFile);
            // Clear stale lock older than 15 minutes
            if (is_int($mtime) && (time() - $mtime) > 900) {
                @unlink($this->lockFile);
            } else {
                return false;
            }
        }
        $dir = dirname($this->lockFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return @file_put_contents($this->lockFile, (string) getmypid()) !== false;
    }

    private function releaseLock(): void
    {
        if (is_file($this->lockFile)) {
            @unlink($this->lockFile);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeCache(array $data): void
    {
        $dir = dirname($this->cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->cacheFile, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<int, string> $headers
     * @return array{ok: bool, status_code: int, body: string, error: ?string}
     */
    private function fetchUrl(string $url, array $headers = [], bool $followRedirects = false): array
    {
        if ($this->httpFetcher !== null) {
            return ($this->httpFetcher)($url, $headers);
        }

        if (!extension_loaded('curl')) {
            return ['ok' => false, 'status_code' => 0, 'body' => '', 'error' => 'ext-curl is not loaded'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status_code' => 0, 'body' => '', 'error' => 'Failed to init cURL'];
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $followRedirects ? 60 : 12,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => $followRedirects,
            CURLOPT_MAXREDIRS => $followRedirects ? 3 : 0,
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || !is_string($raw)) {
            return ['ok' => false, 'status_code' => 0, 'body' => '', 'error' => sprintf('cURL error (%d): %s', $errno, $err)];
        }

        return [
            'ok' => $code >= 200 && $code < 300,
            'status_code' => $code,
            'body' => $raw,
            'error' => ($code >= 200 && $code < 300) ? null : ('HTTP ' . $code),
        ];
    }

    /**
     * @return array{exit_code: int, output: string}
     */
    private function runShell(string $command, string $cwd): array
    {
        if ($this->commandRunner !== null) {
            return ($this->commandRunner)($command, $cwd);
        }

        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($command, $descriptors, $pipes, $cwd);
        if (!is_resource($proc)) {
            return ['exit_code' => 1, 'output' => 'Unable to execute command'];
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return [
            'exit_code' => $code,
            'output' => trim((string) $stdout . "\n" . (string) $stderr),
        ];
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        /** @var SplFileInfo $item */
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
