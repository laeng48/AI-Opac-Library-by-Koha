-- ============================================================================
-- AI-Powered Library Discovery & Recommendation System (Next-Gen AI OPAC)
-- Migration: 003_phase1_academic_tools.sql
-- Purpose: Phase 1 Academic Tools — Facet columns on biblios, Reading Lists,
--          Course Reserves, and Serial Holdings
-- Target: MySQL 8.0+ (InnoDB, utf8mb4_unicode_ci)
-- Idempotent: Safe to execute multiple times
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+07:00';

-- ----------------------------------------------------------------------------
-- 1. Idempotently add facet columns & indexes to `biblios`
-- ----------------------------------------------------------------------------
SET @db_name = DATABASE();

SET @col_item_type = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND COLUMN_NAME = 'item_type'
);
SET @sql_item_type = IF(
    @col_item_type = 0,
    "ALTER TABLE `biblios` ADD COLUMN `item_type` VARCHAR(64) NULL DEFAULT 'BOOK' AFTER `language`",
    'SELECT 1'
);
PREPARE stmt FROM @sql_item_type;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_branch_code = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND COLUMN_NAME = 'branch_code'
);
SET @sql_branch_code = IF(
    @col_branch_code = 0,
    'ALTER TABLE `biblios` ADD COLUMN `branch_code` VARCHAR(64) NULL AFTER `item_type`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_branch_code;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_shelving_location = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND COLUMN_NAME = 'shelving_location'
);
SET @sql_shelving_location = IF(
    @col_shelving_location = 0,
    'ALTER TABLE `biblios` ADD COLUMN `shelving_location` VARCHAR(128) NULL AFTER `branch_code`',
    'SELECT 1'
);
PREPARE stmt FROM @sql_shelving_location;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_item_type = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND INDEX_NAME = 'idx_biblios_item_type'
);
SET @sql_idx_item_type = IF(
    @idx_item_type = 0,
    'ALTER TABLE `biblios` ADD INDEX `idx_biblios_item_type` (`item_type`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_item_type;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_branch_code = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND INDEX_NAME = 'idx_biblios_branch_code'
);
SET @sql_idx_branch_code = IF(
    @idx_branch_code = 0,
    'ALTER TABLE `biblios` ADD INDEX `idx_biblios_branch_code` (`branch_code`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_branch_code;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_shelving_location = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'biblios' AND INDEX_NAME = 'idx_biblios_shelving_location'
);
SET @sql_idx_shelving_location = IF(
    @idx_shelving_location = 0,
    'ALTER TABLE `biblios` ADD INDEX `idx_biblios_shelving_location` (`shelving_location`)',
    'SELECT 1'
);
PREPARE stmt FROM @sql_idx_shelving_location;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ----------------------------------------------------------------------------
-- 2. reading_lists: รายการหนังสือส่วนตัวและรายการแชร์สาธารณะของสมาชิก
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `reading_lists` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `is_public` TINYINT(1) NOT NULL DEFAULT 0,
    `share_token` VARCHAR(64) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reading_lists_share_token` (`share_token`),
    INDEX `idx_reading_lists_user` (`user_id`, `updated_at`),
    CONSTRAINT `fk_reading_lists_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. reading_list_items: รายการหนังสือภายในแต่ละ Reading List
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `reading_list_items` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `list_id` BIGINT UNSIGNED NOT NULL,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `note` TEXT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reading_list_item` (`list_id`, `biblio_id`),
    INDEX `idx_reading_list_items_sort` (`list_id`, `sort_order`, `created_at`),
    CONSTRAINT `fk_reading_list_items_list`
        FOREIGN KEY (`list_id`) REFERENCES `reading_lists` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_reading_list_items_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. course_reserves: หนังสือสำรองรายวิชา (Course Reserves)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `course_reserves` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `course_code` VARCHAR(64) NOT NULL,
    `course_name` VARCHAR(255) NOT NULL,
    `instructor_name` VARCHAR(255) NOT NULL,
    `department` VARCHAR(255) NULL,
    `semester` VARCHAR(64) NOT NULL,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `note` TEXT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_course_reserves_course` (`course_code`, `semester`),
    INDEX `idx_course_reserves_active` (`is_active`, `semester`),
    INDEX `idx_course_reserves_biblio` (`biblio_id`),
    CONSTRAINT `fk_course_reserves_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. serial_holdings: วารสารและสิ่งพิมพ์ต่อเนื่อง (Serials & Periodicals)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `serial_holdings` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `biblio_id` BIGINT UNSIGNED NOT NULL,
    `branch_code` VARCHAR(64) NULL,
    `issn` VARCHAR(32) NULL,
    `volume` VARCHAR(64) NULL,
    `issue` VARCHAR(64) NULL,
    `pub_date` VARCHAR(64) NULL,
    `status` ENUM('received', 'expected', 'missing', 'bound') NOT NULL DEFAULT 'received',
    `call_number` VARCHAR(128) NULL,
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_serial_holdings_biblio` (`biblio_id`, `volume`, `issue`),
    INDEX `idx_serial_holdings_issn` (`issn`),
    INDEX `idx_serial_holdings_status` (`status`, `branch_code`),
    CONSTRAINT `fk_serial_holdings_biblio`
        FOREIGN KEY (`biblio_id`) REFERENCES `biblios` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
