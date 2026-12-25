-- ==============================================================================
-- Phase 4: WordPress-Style System Updater & Database Migration Tracker
-- Safe, idempotent DDL for MySQL 8.0+ (utf8mb4)
-- ==============================================================================

CREATE TABLE IF NOT EXISTS schema_migrations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    filename VARCHAR(255) NOT NULL,
    checksum CHAR(64) NOT NULL,
    applied_by_version VARCHAR(32) NULL,
    execution_ms INT UNSIGNED NOT NULL DEFAULT 0,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_schema_migrations_filename (filename)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS system_update_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    from_version VARCHAR(32) NOT NULL,
    to_version VARCHAR(32) NOT NULL,
    update_method VARCHAR(32) NOT NULL DEFAULT 'git',
    status VARCHAR(32) NOT NULL DEFAULT 'running',
    backup_path VARCHAR(500) NULL,
    migrations_applied JSON NULL,
    log_output MEDIUMTEXT NULL,
    error_message TEXT NULL,
    triggered_by INT UNSIGNED NULL,
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at DATETIME NULL,
    KEY idx_system_update_logs_status (status),
    KEY idx_system_update_logs_started (started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
