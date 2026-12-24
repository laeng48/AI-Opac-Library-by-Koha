-- ============================================================================
-- AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)
-- Migration: 004_phase2_koha_auto_sync.sql
-- Purpose: Phase 2 Koha Auto-Sync — Incremental Sync via Koha REST API & OAI-PMH
-- Target: MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci)
-- Idempotent: Safe to execute multiple times
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- 1. Idempotently add `koha_synced_at` column & indexes to `biblios`
-- ----------------------------------------------------------------------------
SET @db_name = DATABASE();

SET @col_koha_synced_at = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND COLUMN_NAME = 'koha_synced_at'
);
SET @sql_koha_synced_at = IF(
    @col_koha_synced_at = 0,
    'ALTER TABLE `biblios` ADD COLUMN `koha_synced_at` DATETIME NULL AFTER `ils_biblio_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_koha_synced_at;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_koha_synced_at = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND INDEX_NAME = 'idx_biblios_koha_synced_at'
);
SET @sql_idx_koha_synced_at = IF(
    @idx_koha_synced_at = 0,
    'ALTER TABLE `biblios` ADD INDEX `idx_biblios_koha_synced_at` (`koha_synced_at`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_koha_synced_at;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_ils_biblio_id = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND INDEX_NAME = 'idx_biblios_ils_biblio_id'
);
SET @sql_idx_ils_biblio_id = IF(
    @idx_ils_biblio_id = 0,
    'ALTER TABLE `biblios` ADD INDEX `idx_biblios_ils_biblio_id` (`ils_biblio_id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_ils_biblio_id;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- 2. koha_sync_runs: ประวัติและสถานะการซิงก์ข้อมูลบรรณานุกรมจาก Koha
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `koha_sync_runs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `sync_mode` ENUM('oai_pmh', 'koha_rest') NOT NULL DEFAULT 'koha_rest',
    `trigger_type` ENUM('scheduled', 'manual') NOT NULL DEFAULT 'manual',
    `triggered_by` BIGINT UNSIGNED NULL,
    `since_timestamp` DATETIME NULL,
    `status` ENUM('running', 'completed', 'failed') NOT NULL DEFAULT 'running',
    `fetched_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `inserted_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `updated_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `suppressed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `error_message` TEXT NULL,
    `summary_json` JSON NULL,
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `finished_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_koha_sync_runs_status` (`status`),
    INDEX `idx_koha_sync_runs_started_at` (`started_at`),
    INDEX `idx_koha_sync_runs_triggered_by` (`triggered_by`),
    CONSTRAINT `fk_koha_sync_runs_user`
        FOREIGN KEY (`triggered_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. koha_sync_settings: การตั้งค่า Koha Auto-Sync (Key-Value)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `koha_sync_settings` (
    `setting_key` VARCHAR(100) NOT NULL,
    `setting_value` TEXT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `koha_sync_settings` (`setting_key`, `setting_value`) VALUES
    ('sync_enabled', '0'),
    ('sync_mode', 'koha_rest'),
    ('oai_pmh_url', ''),
    ('oai_metadata_prefix', 'marcxml'),
    ('sync_interval_hours', '24'),
    ('auto_suppress_deleted', '1'),
    ('last_successful_sync_at', '');
