<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Automated Database Migration Runner (MySQL 8.0 & SQLite compatible).
 *
 * Tracks applied SQL files in `schema_migrations`, automatically bootstraps
 * existing legacy installations (001-005) without re-running destructive DDL,
 * and applies any new numbered `.sql` files in `database/migrations/` in order.
 */
final class MigrationService
{
    private readonly string $migrationsDir;

    /**
     * Marker table/column probes used to detect already-applied legacy migrations
     * when bootstrapping an existing database that predates `schema_migrations`.
     *
     * @var array<string, array{table: string, column?: string}>
     */
    private const LEGACY_PROBES = [
        '001_init_schema.sql' => ['table' => 'biblios'],
        '002_add_koha_patron_link.sql' => ['table' => 'users', 'column' => 'koha_patron_id'],
        '003_phase1_academic_tools.sql' => ['table' => 'reading_lists'],
        '004_phase2_koha_auto_sync.sql' => ['table' => 'koha_sync_settings'],
        '005_phase3_ux_engagement.sql' => ['table' => 'library_news'],
        '006_system_updater.sql' => ['table' => 'system_update_logs'],
    ];

    public function __construct(
        private readonly PDO $pdo,
        ?string $migrationsDir = null
    ) {
        $this->migrationsDir = $migrationsDir ?? (dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    }

    /**
     * Ensure tracking tables exist and bootstrap legacy migrations if needed.
     */
    public function ensureTrackingTables(string $appVersion = '1.1.0'): void
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $sql1 = 'CREATE TABLE IF NOT EXISTS schema_migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                filename TEXT NOT NULL UNIQUE,
                checksum TEXT NOT NULL,
                applied_by_version TEXT NULL,
                execution_ms INTEGER NOT NULL DEFAULT 0,
                applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )';
            $sql2 = 'CREATE TABLE IF NOT EXISTS system_update_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                from_version TEXT NOT NULL,
                to_version TEXT NOT NULL,
                update_method TEXT NOT NULL DEFAULT \'git\',
                status TEXT NOT NULL DEFAULT \'running\',
                backup_path TEXT NULL,
                migrations_applied TEXT NULL,
                log_output TEXT NULL,
                error_message TEXT NULL,
                triggered_by INTEGER NULL,
                started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                finished_at TEXT NULL
            )';
        } else {
            $sql1 = 'CREATE TABLE IF NOT EXISTS schema_migrations (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                filename VARCHAR(255) NOT NULL,
                checksum CHAR(64) NOT NULL,
                applied_by_version VARCHAR(32) NULL,
                execution_ms INT UNSIGNED NOT NULL DEFAULT 0,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_schema_migrations_filename (filename)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
            $sql2 = 'CREATE TABLE IF NOT EXISTS system_update_logs (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                from_version VARCHAR(32) NOT NULL,
                to_version VARCHAR(32) NOT NULL,
                update_method VARCHAR(32) NOT NULL DEFAULT \'git\',
                status VARCHAR(32) NOT NULL DEFAULT \'running\',
                backup_path VARCHAR(500) NULL,
                migrations_applied JSON NULL,
                log_output MEDIUMTEXT NULL,
                error_message TEXT NULL,
                triggered_by INT UNSIGNED NULL,
                started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                finished_at DATETIME NULL,
                KEY idx_system_update_logs_status (status),
                KEY idx_system_update_logs_started (started_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }

        $s1 = $this->pdo->prepare($sql1);
        $s1->execute();
        $s2 = $this->pdo->prepare($sql2);
        $s2->execute();

        $this->bootstrapLegacyMigrations($appVersion);
    }

    /**
     * Return migration status: applied files, pending files, and summary flags.
     *
     * @return array{
     *     migrations_dir: string,
     *     total_files: int,
     *     applied_count: int,
     *     pending_count: int,
     *     up_to_date: bool,
     *     applied: list<array<string, mixed>>,
     *     pending: list<array{filename: string, checksum: string, size_bytes: int}>
     * }
     */
    public function getStatus(string $appVersion = '1.1.0'): array
    {
        $this->ensureTrackingTables($appVersion);

        $files = $this->discoverMigrationFiles();
        $appliedMap = $this->fetchAppliedMap();

        $appliedList = array_values($appliedMap);
        $pendingList = [];

        foreach ($files as $filename => $path) {
            if (!isset($appliedMap[$filename])) {
                $content = (string) @file_get_contents($path);
                $pendingList[] = [
                    'filename' => $filename,
                    'checksum' => hash('sha256', $content),
                    'size_bytes' => strlen($content),
                ];
            }
        }

        return [
            'migrations_dir' => $this->migrationsDir,
            'total_files' => count($files),
            'applied_count' => count($appliedList),
            'pending_count' => count($pendingList),
            'up_to_date' => count($pendingList) === 0,
            'applied' => $appliedList,
            'pending' => $pendingList,
        ];
    }

    /**
     * Execute all pending `.sql` migrations in ascending filename order.
     *
     * @return array{
     *     ok: bool,
     *     applied: list<array{filename: string, execution_ms: int, statements: int}>,
     *     failed: ?array{filename: string, error: string},
     *     remaining: int
     * }
     */
    public function runPending(string $appVersion = '1.1.0'): array
    {
        $this->ensureTrackingTables($appVersion);

        $files = $this->discoverMigrationFiles();
        $appliedMap = $this->fetchAppliedMap();

        $pending = [];
        foreach ($files as $filename => $path) {
            if (!isset($appliedMap[$filename])) {
                $pending[$filename] = $path;
            }
        }

        $appliedNow = [];
        $failed = null;
        $totalPending = count($pending);

        foreach ($pending as $filename => $path) {
            $rawSql = @file_get_contents($path);
            if (!is_string($rawSql)) {
                $failed = ['filename' => $filename, 'error' => 'Unable to read migration file.'];
                break;
            }

            $checksum = hash('sha256', $rawSql);
            $statements = $this->splitSqlStatements($rawSql);
            $startNs = hrtime(true);

            try {
                $executed = 0;
                foreach ($statements as $sql) {
                    $trimmed = trim($sql);
                    if ($trimmed === '') {
                        continue;
                    }
                    $stmt = $this->pdo->prepare($trimmed);
                    $stmt->execute();
                    $executed++;
                }

                $elapsedMs = (int) max(0, round((hrtime(true) - $startNs) / 1_000_000));
                $this->recordApplied($filename, $checksum, $appVersion, $elapsedMs);

                $appliedNow[] = [
                    'filename' => $filename,
                    'execution_ms' => $elapsedMs,
                    'statements' => $executed,
                ];
            } catch (Throwable $e) {
                $failed = [
                    'filename' => $filename,
                    'error' => $e->getMessage(),
                ];
                break;
            }
        }

        return [
            'ok' => $failed === null,
            'applied' => $appliedNow,
            'failed' => $failed,
            'remaining' => max(0, $totalPending - count($appliedNow)),
        ];
    }

    /**
     * Split a multi-statement SQL script into individual statements while respecting
     * string literals, backtick identifiers, and single/multi-line SQL comments.
     *
     * @return list<string>
     */
    public function splitSqlStatements(string $sql): array
    {
        $len = strlen($sql);
        $statements = [];
        $buffer = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $buffer .= "\n";
                }
                continue;
            }

            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }

            if (!$inSingle && !$inDouble && !$inBacktick) {
                if ($ch === '-' && $next === '-') {
                    $inLineComment = true;
                    $i++;
                    continue;
                }
                if ($ch === '#') {
                    $inLineComment = true;
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $inBlockComment = true;
                    $i++;
                    continue;
                }
            }

            if ($ch === '\'' && !$inDouble && !$inBacktick) {
                if ($inSingle && $next === '\'') {
                    $buffer .= "''";
                    $i++;
                    continue;
                }
                if (!($inSingle && $i > 0 && $sql[$i - 1] === '\\')) {
                    $inSingle = !$inSingle;
                }
            } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
                if (!($inDouble && $i > 0 && $sql[$i - 1] === '\\')) {
                    $inDouble = !$inDouble;
                }
            } elseif ($ch === '`' && !$inSingle && !$inDouble) {
                $inBacktick = !$inBacktick;
            }

            if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $tail = trim($buffer);
        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }

    /**
     * @return array<string, string> filename => absolute path (sorted ascending)
     */
    private function discoverMigrationFiles(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $entries = @scandir($this->migrationsDir);
        if (!is_array($entries)) {
            return [];
        }

        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!str_ends_with(strtolower($entry), '.sql')) {
                continue;
            }
            $full = $this->migrationsDir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($full)) {
                $files[$entry] = $full;
            }
        }

        ksort($files, SORT_NATURAL);
        return $files;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fetchAppliedMap(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT filename, checksum, applied_by_version, execution_ms, applied_at
             FROM schema_migrations
             ORDER BY filename ASC'
        );
        $stmt->execute();

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $row) {
            $fn = (string) ($row['filename'] ?? '');
            if ($fn !== '') {
                $map[$fn] = [
                    'filename' => $fn,
                    'checksum' => (string) ($row['checksum'] ?? ''),
                    'applied_by_version' => $row['applied_by_version'] ?? null,
                    'execution_ms' => (int) ($row['execution_ms'] ?? 0),
                    'applied_at' => (string) ($row['applied_at'] ?? ''),
                ];
            }
        }
        return $map;
    }

    private function recordApplied(string $filename, string $checksum, string $appVersion, int $executionMs): void
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO schema_migrations (filename, checksum, applied_by_version, execution_ms, applied_at)
             VALUES (:filename, :checksum, :applied_by_version, :execution_ms, :applied_at)'
        );
        $stmt->bindValue(':filename', $filename, PDO::PARAM_STR);
        $stmt->bindValue(':checksum', $checksum, PDO::PARAM_STR);
        $stmt->bindValue(':applied_by_version', $appVersion !== '' ? $appVersion : null, $appVersion !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
        $stmt->bindValue(':execution_ms', max(0, $executionMs), PDO::PARAM_INT);
        $stmt->bindValue(':applied_at', $now, PDO::PARAM_STR);
        $stmt->execute();
    }

    /**
     * For existing installations that already ran 001..005 manually before `schema_migrations` existed,
     * detect existing tables/columns and mark those legacy migrations as applied so they are never re-executed.
     */
    private function bootstrapLegacyMigrations(string $appVersion): void
    {
        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM schema_migrations');
        $countStmt->execute();
        if ((int) $countStmt->fetchColumn() > 0) {
            return;
        }

        $files = $this->discoverMigrationFiles();
        foreach (self::LEGACY_PROBES as $filename => $probe) {
            if (!isset($files[$filename])) {
                continue;
            }
            $exists = isset($probe['column'])
                ? $this->columnExists($probe['table'], $probe['column'])
                : $this->tableExists($probe['table']);
            if ($exists) {
                $content = (string) @file_get_contents($files[$filename]);
                $this->recordApplied($filename, hash('sha256', $content), $appVersion . '-bootstrap', 0);
            }
        }
    }

    private function tableExists(string $tableName): bool
    {
        if (preg_match('/^[a-zA-Z0-9_]+$/', $tableName) !== 1) {
            throw new RuntimeException('Invalid table name.');
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM sqlite_master WHERE type = \'table\' AND name = :name LIMIT 1'
            );
            $stmt->bindValue(':name', $tableName, PDO::PARAM_STR);
            $stmt->execute();
            return $stmt->fetchColumn() !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :name LIMIT 1'
        );
        $stmt->bindValue(':name', $tableName, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    private function columnExists(string $tableName, string $columnName): bool
    {
        if (!$this->tableExists($tableName)) {
            return false;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->prepare('SELECT sql FROM sqlite_master WHERE type = \'table\' AND name = :name LIMIT 1');
            $stmt->bindValue(':name', $tableName, PDO::PARAM_STR);
            $stmt->execute();
            $ddl = (string) $stmt->fetchColumn();
            return stripos($ddl, $columnName) !== false;
        }

        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tname AND COLUMN_NAME = :cname LIMIT 1'
        );
        $stmt->bindValue(':tname', $tableName, PDO::PARAM_STR);
        $stmt->bindValue(':cname', $columnName, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }
}
