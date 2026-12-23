-- ============================================================================
-- AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)
-- Migration: 002_add_koha_patron_link.sql
-- Purpose: Store explicit LDAP user <-> Koha patron account linkage
-- Target: MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- Add Koha patron linkage columns to `users` table (idempotent via INFORMATION_SCHEMA)
SET @db_name = DATABASE();

SET @col_patron = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'koha_patron_id'
);
SET @sql_patron = IF(
    @col_patron = 0,
    'ALTER TABLE `users` ADD COLUMN `koha_patron_id` BIGINT UNSIGNED NULL AFTER `role`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_patron;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_card = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'koha_cardnumber'
);
SET @sql_card = IF(
    @col_card = 0,
    'ALTER TABLE `users` ADD COLUMN `koha_cardnumber` VARCHAR(100) NULL AFTER `koha_patron_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_card;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_linked = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND COLUMN_NAME = 'koha_linked_at'
);
SET @sql_linked = IF(
    @col_linked = 0,
    'ALTER TABLE `users` ADD COLUMN `koha_linked_at` DATETIME NULL AFTER `koha_cardnumber`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_linked;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_patron = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_koha_patron_id'
);
SET @sql_idx_patron = IF(
    @idx_patron = 0,
    'ALTER TABLE `users` ADD INDEX `idx_users_koha_patron_id` (`koha_patron_id`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_patron;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_card = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_users_koha_cardnumber'
);
SET @sql_idx_card = IF(
    @idx_card = 0,
    'ALTER TABLE `users` ADD INDEX `idx_users_koha_cardnumber` (`koha_cardnumber`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_card;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
